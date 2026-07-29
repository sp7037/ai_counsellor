<?php

namespace Tests\Feature\Leads;

use App\Enums\Configuration\CatalogueStatus;
use App\Enums\Knowledge\KnowledgeFeeType;
use App\Enums\Knowledge\KnowledgePublishableStatus;
use App\Models\Course;
use App\Models\KnowledgeAlias;
use App\Models\KnowledgeFee;
use App\Models\Lead;
use App\Models\TenantSettings;
use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationCaptureRequiredFieldsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{tenant: \App\Models\Tenant, owner: \App\Models\User, key: \App\Models\WidgetKey, token: string}
     */
    private function setupIrmeStyleTenant(): array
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
        KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'Partner',
            'variant_label' => 'Partner',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 7000000,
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
            'body' => 'The CMS ED handbook costs INR 490 including delivery.',
        ], $owner);
        $service->publish($book, $owner);

        \App\Models\KnowledgeDocument::query()->create([
            'tenant_id' => $tenant->id,
            'uuid' => (string) str()->uuid(),
            'display_name' => 'CMS ED Handbook',
            'storage_path' => 'https://irme.in/shop/',
            'source_url' => 'https://irme.in/shop/',
            'mime_type' => 'text/html',
            'size_bytes' => 0,
            'checksum' => hash('sha256', 'cms-ed-book-loc'),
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

    public function test_fresh_visitor_name_mobile_then_city_prompt_with_location_chip(): void
    {
        ['token' => $token] = $this->setupIrmeStyleTenant();

        $fee = $this->postMessage($token, 'CMS ED fee');
        $this->assertStringContainsStringIgnoringCase('name', (string) $fee->json('reply.body'));

        $name = $this->postMessage($token, 'My name is Anita Sharma');
        $this->assertStringContainsStringIgnoringCase('mobile', (string) $name->json('reply.body'));

        $mobile = $this->postMessage($token, '9876543210');
        $body = (string) $mobile->json('reply.body');

        $this->assertStringContainsString('Which city are you currently located in?', $body);
        $this->assertTrue((bool) $mobile->json('show_location_chip'));
        $this->assertStringNotContainsString('A counsellor can follow up', $body);

        $lead = Lead::query()->first();
        $this->assertNotNull($lead);
        $pq = $lead->metadata['progressive_qualification'] ?? [];
        $this->assertTrue(empty($pq['contact_ready']));
    }

    public function test_existing_city_is_reused_and_not_asked_again(): void
    {
        ['tenant' => $tenant, 'token' => $token] = $this->setupIrmeStyleTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'My name is Anita Sharma');
        $this->postMessage($token, '9876543210');
        $city = $this->postMessage($token, 'I am currently located in Ranchi');

        $this->assertStringNotContainsString('Which city are you currently located in?', (string) $city->json('reply.body'));
        $this->assertFalse((bool) $city->json('show_location_chip'));
        $this->assertStringContainsString('12th', (string) $city->json('reply.body'));

        $lead = Lead::query()->where('tenant_id', $tenant->id)->first();
        $this->assertSame('Ranchi', $lead?->location);
        $this->assertTrue(empty($lead?->metadata['progressive_qualification']['contact_ready'] ?? null));
    }

    public function test_location_from_different_site_is_not_reused(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->setupIrmeStyleTenant();

        $siteA = $tenant->sites()->first();
        $siteB = $tenant->sites()->create([
            'uuid' => (string) str()->uuid(),
            'name' => 'Other IRME Site',
            'primary_domain' => 'other.example.test',
            'status' => 'active',
        ]);

        Lead::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $siteB->id,
            'full_name' => 'Anita Sharma',
            'mobile' => '9876543210',
            'location' => 'OldSiteCity',
            'source' => 'widget_conversation',
            'metadata' => [
                'city_state' => 'OldSiteCity',
                'location_provenance' => 'visitor_declared_residence',
            ],
        ]);

        $token = $this->postJson('/widget/v1/session', [
            'widget_key' => $key->public_key,
        ], [
            'Origin' => 'http://127.0.0.1:8000',
        ])->json('session_token');

        // Force session onto site A when possible.
        $session = \App\Models\WidgetSession::query()->latest('id')->first();
        if ($session && $siteA) {
            $session->forceFill(['tenant_site_id' => $siteA->id])->save();
            $session->conversation?->forceFill(['tenant_site_id' => $siteA->id])->save();
        }

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'My name is Anita Sharma');
        $mobile = $this->postMessage($token, '9876543210');

        $this->assertStringContainsString('Which city are you currently located in?', (string) $mobile->json('reply.body'));
        $this->assertStringNotContainsString('OldSiteCity', (string) $mobile->json('reply.body'));
    }

    public function test_factual_interrupt_answers_then_resumes_city_capture(): void
    {
        ['token' => $token] = $this->setupIrmeStyleTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'My name is Anita Sharma');
        $this->postMessage($token, '9876543210');

        $interrupt = $this->postMessage($token, 'What is CMS ED book price?');
        $body = (string) $interrupt->json('reply.body');

        $this->assertStringContainsString('490', $body);
        $this->assertStringContainsString('Which city are you currently located in?', $body);
        $this->assertTrue((bool) $interrupt->json('show_location_chip'));
    }

    public function test_lead_completes_after_manual_city_entry(): void
    {
        ['tenant' => $tenant, 'token' => $token] = $this->setupIrmeStyleTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'My name is Anita Sharma');
        $this->postMessage($token, '9876543210');
        $city = $this->postMessage($token, 'I live in Jamshedpur');
        $cityBody = (string) $city->json('reply.body');

        $this->assertStringContainsString('12th', $cityBody);
        $this->assertStringNotContainsString('Which city are you currently located in?', $cityBody);

        $year = $this->postMessage($token, 'I passed 12th in 2022');
        $this->assertStringContainsString('subjects', mb_strtolower((string) $year->json('reply.body')));

        $this->postMessage($token, 'PCB');

        $lead = Lead::query()->where('tenant_id', $tenant->id)->latest('id')->first();
        $this->assertNotNull($lead);
        $this->assertNotEmpty($lead->location);
        $this->assertSame('2022', $lead->metadata['class_12_passing_year'] ?? null);
        $this->assertSame('PCB', $lead->metadata['class_12_subjects'] ?? null);
        $this->assertTrue((bool) ($lead->metadata['progressive_qualification']['contact_ready'] ?? false));
    }

    public function test_browser_location_completes_lead_and_hides_chip(): void
    {
        ['tenant' => $tenant, 'token' => $token] = $this->setupIrmeStyleTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'My name is Anita Sharma');
        $this->postMessage($token, '9876543210');

        $location = $this->postJson('/widget/v1/location', [
            'city' => 'Patna',
            'state' => 'Bihar',
            'consent' => true,
        ], [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();

        $replyBody = (string) $location->json('reply.body');
        $this->assertStringContainsString('Thanks for sharing your location', $replyBody);
        $this->assertStringContainsString('12th', $replyBody);
        $this->assertFalse((bool) $location->json('show_location_chip'));

        $lead = Lead::query()->where('tenant_id', $tenant->id)->latest('id')->first();
        $this->assertSame('Patna', $lead?->location);
        $this->assertSame('browser_geolocation', $lead?->metadata['location_source'] ?? null);

        $followUp = $this->postMessage($token, 'Thanks');
        $this->assertFalse((bool) $followUp->json('show_location_chip'));
        $this->assertStringNotContainsString('Which city are you currently located in?', (string) $followUp->json('reply.body'));
    }

    public function test_existing_name_mobile_course_not_reasked(): void
    {
        ['token' => $token] = $this->setupIrmeStyleTenant();

        $this->postMessage($token, 'CMS ED fee');
        $this->postMessage($token, 'My name is Anita Sharma');
        $mobile = $this->postMessage($token, '9876543210');
        $body = (string) $mobile->json('reply.body');

        $this->assertStringContainsString('Which city are you currently located in?', $body);
        $this->assertStringNotContainsStringIgnoringCase('May I know your name', $body);
        $this->assertStringNotContainsStringIgnoringCase('mobile number', $body);
        $this->assertStringNotContainsStringIgnoringCase('Which course or service', $body);
    }
}
