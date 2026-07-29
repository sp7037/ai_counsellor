<?php

namespace Tests\Feature\Leads;

use App\Enums\Configuration\CatalogueStatus;
use App\Enums\Conversations\ConversationMode;
use App\Enums\Knowledge\KnowledgeFeeType;
use App\Enums\Knowledge\KnowledgePublishableStatus;
use App\Models\Course;
use App\Models\KnowledgeAlias;
use App\Models\KnowledgeDocument;
use App\Models\KnowledgeFee;
use App\Models\Lead;
use App\Models\TenantSettings;
use App\Models\WidgetSession;
use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Leads\LeadNameGuard;
use App\Services\Leads\VisitorProfileResolutionService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class VisitorNameCaptureConsistencyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{tenant: \App\Models\Tenant, owner: \App\Models\User, key: \App\Models\WidgetKey, token: string, course: Course}
     */
    private function setupTenant(): array
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->withTenantContext($owner, $tenant);

        $settings = TenantSettings::query()->firstOrCreate(['tenant_id' => $tenant->id]);
        $settings->metadata = array_merge($settings->metadata ?? [], [
            'lead_required_fields' => 'name,mobile,city,course',
            'progressive_qualification' => [
                'enabled' => true,
                'required_fields' => ['full_name', 'mobile', 'location', 'interested_entity'],
                'contact_ready_fields' => ['full_name', 'mobile', 'location', 'interested_entity'],
                'location_required' => true,
                'interested_entity_required' => true,
                'optional_fields' => ['email', 'preferred_contact_time', 'start_timeline'],
            ],
        ]);
        $settings->save();

        $course = Course::query()->create([
            'tenant_id' => $tenant->id,
            'course_code' => 'CMS-ED',
            'short_name' => 'CMS ED',
            'name' => 'Primary Health Care (CMS ED)',
            'slug' => 'cms-ed',
            'status' => CatalogueStatus::Active->value,
        ]);

        app(KnowledgeAliasResolver::class)->createAlias($tenant, [
            'canonical_label' => 'Primary Health Care (CMS ED)',
            'alias' => 'CMS ED',
            'course_id' => $course->id,
            'status' => KnowledgeAlias::STATUS_ACTIVE,
            'priority' => 100,
        ]);

        KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'Direct',
            'variant_label' => 'Direct',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 2150000,
            'currency' => 'INR',
            'billing_basis' => 'total',
            'course_id' => $course->id,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);

        $service = app(KnowledgeItemService::class);
        $book = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => 'What is the cost of the CMS ED handbook or essential drugs book?',
            'body' => 'The CMS ED handbook costs INR 490 including delivery. Buy at https://irme.in/shop/',
        ], $owner);
        $service->publish($book, $owner);

        KnowledgeDocument::query()->create([
            'tenant_id' => $tenant->id,
            'uuid' => (string) Str::uuid(),
            'display_name' => 'CMS ED Handbook',
            'storage_path' => 'https://irme.in/shop/',
            'source_url' => 'https://irme.in/shop/',
            'mime_type' => 'text/html',
            'size_bytes' => 0,
            'checksum' => hash('sha256', 'cms-ed-book-name'),
            'status' => 'stored',
            'document_code' => 'CMS-ED-BOOK',
            'course_id' => $course->id,
            'document_type' => 'store_link',
        ]);

        app(TenantContext::class)->clear();

        return [
            'tenant' => $tenant,
            'owner' => $owner,
            'key' => $key,
            'token' => $this->widgetSessionToken($key),
            'course' => $course,
        ];
    }

    private function postMessage(string $token, string $body)
    {
        return $this->postJson('/widget/v1/messages', [
            'body' => $body,
            'request_id' => (string) str()->uuid(),
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();
    }

    public function test_confirmed_bare_name_is_not_requested_again(): void
    {
        ['token' => $token] = $this->setupTenant();

        $fee = $this->postMessage($token, 'CMS ED fee');
        $this->assertStringContainsString('May I know your name?', (string) $fee->json('reply.body'));

        $name = $this->postMessage($token, 'Salauddin');
        $body = (string) $name->json('reply.body');

        $this->assertStringNotContainsString('May I know your name?', $body);
        $this->assertStringContainsStringIgnoringCase('mobile', $body);

        $lead = Lead::query()->latest('id')->first();
        $this->assertSame('Salauddin', $lead?->full_name);
        $this->assertSame('Salauddin', $name->json('visitor_profile.resolved_visitor_name'));
    }

    public function test_thank_you_salauddin_followed_by_name_ask_is_impossible(): void
    {
        ['token' => $token] = $this->setupTenant();

        $this->postMessage($token, 'CMS ED fee');
        $response = $this->postMessage($token, 'Salauddin');
        $body = (string) $response->json('reply.body');

        $mentionsNameAsk = str_contains(mb_strtolower($body), 'may i know your name');
        $this->assertFalse($mentionsNameAsk, $body);
    }

    public function test_profile_reconciles_name_when_lead_object_was_stale_weak_placeholder(): void
    {
        ['tenant' => $tenant, 'token' => $token] = $this->setupTenant();

        $this->postMessage($token, 'CMS ED fee');
        $lead = Lead::query()->where('tenant_id', $tenant->id)->latest('id')->first();
        $this->assertNotNull($lead);
        $lead->forceFill(['full_name' => 'Visitor'])->save();

        $response = $this->postMessage($token, 'My name is Salauddin');
        $this->assertStringNotContainsString('May I know your name?', (string) $response->json('reply.body'));
        $this->assertSame('Salauddin', Lead::query()->whereKey($lead->id)->value('full_name'));
    }

    public function test_name_and_mobile_present_asks_city_with_location_chip(): void
    {
        ['token' => $token] = $this->setupTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'Salauddin');
        $mobile = $this->postMessage($token, '9876543210');

        $body = (string) $mobile->json('reply.body');
        $this->assertStringContainsString('Which city are you currently located in?', $body);
        $this->assertTrue((bool) $mobile->json('show_location_chip'));
        $this->assertFalse((bool) $mobile->json('visitor_profile.lead_complete'));
        $this->assertSame('location', $mobile->json('visitor_profile.next_missing_required_field'));
    }

    public function test_factual_book_question_then_city_resumes(): void
    {
        ['token' => $token] = $this->setupTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'Salauddin');
        $this->postMessage($token, '9876543210');

        $interrupt = $this->postMessage($token, 'What is CMS ED book price?');
        $body = (string) $interrupt->json('reply.body');

        $this->assertStringContainsString('490', $body);
        $this->assertStringContainsString('Which city are you currently located in?', $body);
        $this->assertTrue((bool) $interrupt->json('show_location_chip'));
    }

    public function test_page_reload_config_preserves_progress_and_continues_from_city(): void
    {
        ['key' => $key, 'token' => $token] = $this->setupTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'Salauddin');
        $this->postMessage($token, '9876543210');

        $config = $this->getJson('/widget/v1/config', [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        $this->assertTrue((bool) $config->json('restored_session'));
        $this->assertNotEmpty($config->json('messages'));

        $followUp = $this->postMessage($token, 'ok');
        $this->assertStringContainsString('Which city are you currently located in?', (string) $followUp->json('reply.body'));
        $this->assertSame('Salauddin', Lead::query()->latest('id')->value('full_name'));
    }

    public function test_complete_lead_does_not_repeat_required_fields(): void
    {
        ['tenant' => $tenant, 'token' => $token] = $this->setupTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'Salauddin');
        $this->postMessage($token, '9876543210');
        $city = $this->postMessage($token, 'I am currently located in Ranchi');
        $this->assertStringContainsString('12th', (string) $city->json('reply.body'));
        $year = $this->postMessage($token, 'I passed 12th in 2021');
        $this->assertStringContainsString('subjects', mb_strtolower((string) $year->json('reply.body')));
        $done = $this->postMessage($token, 'PCB');

        $body = (string) $done->json('reply.body');
        $this->assertStringNotContainsString('May I know your name?', $body);
        $this->assertStringNotContainsStringIgnoringCase('mobile number', $body);
        $this->assertStringNotContainsString('Which city are you currently located in?', $body);
        $this->assertStringNotContainsStringIgnoringCase('Which course or service', $body);
        $lead = Lead::query()->where('tenant_id', $tenant->id)->latest('id')->first();
        $this->assertTrue((bool) (
            $done->json('visitor_profile.lead_complete')
            || ($lead?->metadata['progressive_qualification']['contact_ready'] ?? false)
        ));
    }

    public function test_fresh_visitor_receives_no_previous_identity(): void
    {
        ['key' => $key] = $this->setupTenant();
        $tokenA = $this->widgetSessionToken($key);
        $this->postMessage($tokenA, 'CMS ED fee');
        $this->postMessage($tokenA, 'Salauddin');

        $tokenB = $this->widgetSessionToken($key);
        $fresh = $this->postMessage($tokenB, 'CMS ED fee');
        $this->assertStringContainsString('May I know your name?', (string) $fresh->json('reply.body'));
        $this->assertNull($fresh->json('visitor_profile.resolved_visitor_name'));
    }

    public function test_cross_tenant_name_is_never_reused(): void
    {
        ['key' => $keyA] = $this->setupTenant();
        $tokenA = $this->widgetSessionToken($keyA);
        $this->postMessage($tokenA, 'CMS ED fee');
        $this->postMessage($tokenA, 'Salauddin');

        ['key' => $keyB] = $this->setupTenant();
        $tokenB = $this->widgetSessionToken($keyB);
        $response = $this->postMessage($tokenB, 'CMS ED fee');

        $this->assertStringContainsString('May I know your name?', (string) $response->json('reply.body'));
        $this->assertNull($response->json('visitor_profile.resolved_visitor_name'));
    }

    public function test_restarted_conversation_resets_handoff_request_flag_on_new_session(): void
    {
        ['key' => $key, 'token' => $token] = $this->setupTenant();
        $this->postMessage($token, 'CMS ED fee');

        $session = WidgetSession::query()->latest('id')->first();
        $session?->conversation?->forceFill(['mode' => ConversationMode::HandoffRequested->value])->save();

        $config = $this->getJson('/widget/v1/config', [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();
        $this->assertTrue((bool) $config->json('handoff_requested'));

        $newToken = $this->widgetSessionToken($key);
        $freshConfig = $this->getJson('/widget/v1/config', [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$newToken,
        ])->assertOk();
        $this->assertFalse((bool) $freshConfig->json('handoff_requested'));
        $this->assertSame('ai', $freshConfig->json('mode'));
    }

    public function test_handoff_cta_persistence_does_not_alter_next_field_or_suppress_book_answer(): void
    {
        ['token' => $token] = $this->setupTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'Salauddin');
        $this->postMessage($token, '9876543210');

        $book = $this->postMessage($token, 'I want to buy CMS ED book');
        $body = (string) $book->json('reply.body');

        $this->assertStringContainsString('irme.in/shop', $body);
        $this->assertStringContainsString('Which city are you currently located in?', $body);
        $this->assertSame('location', $book->json('visitor_profile.next_missing_required_field'));
        // Handoff eligibility must not clear next-field capture.
        $this->assertNotNull($book->json('visitor_profile'));
    }

    public function test_visitor_profile_resolution_service_sources(): void
    {
        ['tenant' => $tenant, 'token' => $token] = $this->setupTenant();
        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'Salauddin');

        $lead = Lead::query()->where('tenant_id', $tenant->id)->latest('id')->first();
        $conversation = $lead?->conversation;
        $this->assertNotNull($conversation);

        $profile = app(VisitorProfileResolutionService::class)->resolve($tenant, $conversation, $lead);
        $this->assertSame('Salauddin', $profile['full_name']);
        $this->assertSame('conversation_lead', $profile['full_name_source']);
        $this->assertContains('full_name', $profile['known_fields']);
        $this->assertNotContains('full_name', $profile['missing_required_fields']);
    }

    public function test_lead_name_guard_extracts_bare_and_leading_names(): void
    {
        $guard = app(LeadNameGuard::class);
        $this->assertSame('Salauddin', $guard->extractFromMessage('Salauddin', true));
        $this->assertSame('Salauddin', $guard->extractFromMessage('Salauddin, CMS ED fee kya hai?'));
        $this->assertNull($guard->extractFromMessage('CMS ED fee', true));
    }
}
