<?php

namespace Tests\Feature\Leads;

use App\Enums\Conversations\MessageRole;
use App\Models\KnowledgeAlias;
use App\Models\Lead;
use App\Models\Message;
use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Leads\LeadMobileNormalizer;
use App\Services\Leads\LeadNameGuard;
use App\Services\Leads\ProgressiveLeadQualificationService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P4C progressive tenant-safe lead qualification.
 * Course/city/phone values appear only as fixture data.
 */
class ProgressiveLeadQualificationTest extends TestCase
{
    use RefreshDatabase;

    private function publishFaq($tenant, $owner, string $title, string $body): void
    {
        $this->withTenantContext($owner, $tenant);
        $service = app(KnowledgeItemService::class);
        $item = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => $title,
            'body' => $body,
        ], $owner);
        $service->publish($item, $owner);
        app(TenantContext::class)->clear();
    }

    private function alias($tenant, string $canonical, string $alias): KnowledgeAlias
    {
        return app(KnowledgeAliasResolver::class)->createAlias($tenant, [
            'canonical_label' => $canonical,
            'alias' => $alias,
            'status' => 'active',
            'priority' => 100,
        ]);
    }

    private function postMessage(string $token, string $body, ?string $requestId = null)
    {
        return $this->postJson('/widget/v1/messages', array_filter([
            'body' => $body,
            'request_id' => $requestId ?? (string) str()->uuid(),
        ]), [
            'Origin' => 'http://127.0.0.1:8000',
            'Authorization' => 'Bearer '.$token,
        ])->assertOk();
    }

    public function test_greeting_does_not_trigger_qualification_question(): void
    {
        ['key' => $key] = $this->createWidgetReadyTenant();
        $token = $this->widgetSessionToken($key);

        $response = $this->postMessage($token, 'Hi');
        $body = (string) $response->json('reply.body');

        $this->assertStringNotContainsStringIgnoringCase('mobile', $body);
        $this->assertStringNotContainsStringIgnoringCase('May I know your name', $body);
        $this->assertStringNotContainsStringIgnoringCase('Aapka naam', $body);
        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }

    public function test_useful_fee_answer_asks_only_for_name(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'What is the Alpha Care fee?', 'The Alpha Care fee is INR 21500.');
        $this->alias($tenant, 'Alpha Care', 'cms ed');
        $token = $this->widgetSessionToken($key);

        $response = $this->postMessage($token, 'Cms ed fee');
        $body = (string) $response->json('reply.body');

        $this->assertTrue(
            str_contains(strtolower($body), '21500')
            || str_contains(strtolower($body), 'fee')
            || str_contains(strtolower($body), 'alpha'),
            'Expected fee answer first, got: '.$body,
        );
        $this->assertStringContainsStringIgnoringCase('name', $body);
        $this->assertStringNotContainsStringIgnoringCase('mobile number', $body);

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($lead);
        $pq = $lead->metadata[ProgressiveLeadQualificationService::META_KEY] ?? [];
        $this->assertSame('full_name', $pq['last_asked_field'] ?? null);
        $this->assertGreaterThanOrEqual(1, (int) ($pq['asked']['full_name']['ask_count'] ?? 0));
    }

    public function test_english_name_capture_then_asks_mobile(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Alpha Care fee', 'Fee is INR 21500.');
        $this->alias($tenant, 'Alpha Care', 'alpha care');
        $token = $this->widgetSessionToken($key);

        $this->postMessage($token, 'Alpha Care fee');
        $response = $this->postMessage($token, 'My name is Rahul Sharma');

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('Rahul Sharma', $lead->full_name);
        $this->assertStringContainsStringIgnoringCase('mobile', (string) $response->json('reply.body'));
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
    }

    public function test_roman_hindi_name_capture(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Beta Health fee', 'Fee is INR 10900.');
        $this->alias($tenant, 'Beta Health', 'cch');
        $token = $this->widgetSessionToken($key);

        $this->postMessage($token, 'Mujhe cch karna hai');
        $response = $this->postMessage($token, 'Mera naam Rahul hai');

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('Rahul', $lead->full_name);
        $body = (string) $response->json('reply.body');
        $this->assertTrue(
            str_contains(strtolower($body), 'mobile')
            || str_contains(strtolower($body), 'number'),
        );
    }

    public function test_valid_indian_mobile_normalised(): void
    {
        $normalizer = app(LeadMobileNormalizer::class);
        $result = $normalizer->extractFromMessage('My mobile is +91 98765-43210');

        $this->assertTrue($result['valid']);
        $this->assertSame('9876543210', $result['canonical']);
        $this->assertStringContainsString('3210', $normalizer->mask($result['canonical']));
    }

    public function test_fee_and_year_not_treated_as_mobile(): void
    {
        $normalizer = app(LeadMobileNormalizer::class);

        $this->assertNull($normalizer->extractFromMessage('Fee is 21500')['canonical']);
        $this->assertNull($normalizer->extractFromMessage('I want admission in 2026')['canonical']);
        $this->assertNull($normalizer->extractFromMessage('OTP is 123456')['canonical']);
    }

    public function test_multiple_fields_one_message_same_lead(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Alpha Care fee', 'Fee is INR 21500.');
        $this->alias($tenant, 'Alpha Care', 'alpha care');
        $token = $this->widgetSessionToken($key);

        $this->postMessage($token, 'Alpha Care fee');
        $this->postMessage(
            $token,
            'My name is Rahul Sharma, mobile is 9876543210, I am from Riverdale.',
        );

        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('Rahul Sharma', $lead->full_name);
        $this->assertSame('9876543210', $lead->mobile);
        $this->assertSame('Riverdale', $lead->location);
    }

    public function test_p4b_course_context_saved_as_interest(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Beta Health overview', 'Beta Health is a community course.');
        $this->alias($tenant, 'Beta Health', 'cch');
        $token = $this->widgetSessionToken($key);

        $this->postMessage($token, 'Mujhe cch karna hai');

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($lead);
        $this->assertTrue(
            str_contains(strtolower((string) $lead->programme_interest), 'beta')
            || str_contains(strtolower((string) $lead->service_interest), 'beta'),
        );
    }

    public function test_location_availability_not_auto_residence(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Is Alpha Care online?', 'Alpha Care study mode is online learning.');
        $this->alias($tenant, 'Alpha Care', 'alpha care');
        $token = $this->widgetSessionToken($key);

        $this->postMessage($token, 'Alpha Care details');
        $this->postMessage($token, 'Riverdale mai ye course hai?');

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->first();
        if ($lead !== null) {
            $meta = is_array($lead->metadata) ? $lead->metadata : [];
            $this->assertNotSame('visitor_declared_residence', $meta['location_provenance'] ?? null);
            if (($meta['location_provenance'] ?? null) === 'requested_service_location') {
                $this->assertNotSame('Riverdale', $lead->location);
            }
        }
        $this->assertTrue(true);
    }

    public function test_explicit_residence_saved(): void
    {
        $guard = app(LeadNameGuard::class);
        $this->assertSame('Rahul', $guard->extractFromMessage('Mera naam Rahul hai'));

        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Alpha Care fee', 'Fee is INR 21500.');
        $this->alias($tenant, 'Alpha Care', 'alpha care');
        $token = $this->widgetSessionToken($key);

        $this->postMessage($token, 'Alpha Care fee');
        $this->postMessage($token, 'Main Riverdale se hoon');

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('Riverdale', $lead->location);
        $this->assertSame('visitor_declared_residence', $lead->metadata['location_provenance'] ?? null);
    }

    public function test_same_conversation_reuses_one_lead(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Alpha Care fee', 'Fee is INR 21500.');
        $this->alias($tenant, 'Alpha Care', 'alpha care');
        $token = $this->widgetSessionToken($key);

        $this->postMessage($token, 'Alpha Care fee');
        $this->postMessage($token, 'My name is Priya');
        $this->postMessage($token, 'My mobile is 9123456789');

        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('Priya', $lead->full_name);
        $this->assertSame('9123456789', $lead->mobile);
    }

    public function test_verified_name_not_overwritten_by_weak_candidate(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Alpha Care fee', 'Fee is INR 21500.');
        $this->alias($tenant, 'Alpha Care', 'alpha care');
        $token = $this->widgetSessionToken($key);

        $this->postMessage($token, 'Alpha Care fee');
        $this->postMessage($token, 'My name is Rahul Sharma');

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $lead->update(['full_name' => 'Rahul Sharma Official']);

        $this->postMessage($token, 'I am interested student');

        $lead->refresh();
        $this->assertSame('Rahul Sharma Official', $lead->full_name);
    }

    public function test_clarification_does_not_append_personal_question(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $token = $this->widgetSessionToken($key);

        $response = $this->postMessage($token, 'Mujhe xyz krna h');
        $body = strtolower((string) $response->json('reply.body'));

        $this->assertTrue(
            str_contains($body, 'course') || str_contains($body, 'programme') || str_contains($body, 'abbreviation'),
        );
        $this->assertStringNotContainsString('may i know your name', $body);
        $this->assertStringNotContainsString('aapka naam', $body);
    }

    public function test_human_request_starts_capture_without_callback_claim(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->createWidgetReadyTenant();
        $token = $this->widgetSessionToken($key);

        $response = $this->postMessage($token, 'I want to talk to a counsellor');
        $body = strtolower((string) $response->json('reply.body'));

        $this->assertStringNotContainsString('callback has been scheduled', $body);
        $this->assertStringNotContainsString('counsellor has accepted', $body);
        $this->assertTrue(
            str_contains($body, 'name') || str_contains($body, 'mobile') || str_contains($body, 'counsellor'),
        );
    }

    public function test_tenant_isolation_for_lead_updates(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA, 'key' => $keyA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $ownerB, 'key' => $keyB] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenantA, $ownerA);
        $this->configureTenantAi($tenantB, $ownerB);
        $this->publishFaq($tenantA, $ownerA, 'Alpha Care fee', 'Fee A 21500');
        $this->alias($tenantA, 'Alpha Care', 'alpha care');
        $this->publishFaq($tenantB, $ownerB, 'Alpha Care fee', 'Fee B 21500');
        $this->alias($tenantB, 'Alpha Care', 'alpha care');

        $tokenA = $this->widgetSessionToken($keyA);
        $tokenB = $this->widgetSessionToken($keyB);

        $this->postMessage($tokenA, 'Alpha Care fee');
        $this->postMessage($tokenA, 'My name is Tenant A Person');
        $this->postMessage($tokenB, 'Alpha Care fee');
        $this->postMessage($tokenB, 'My name is Tenant B Person');

        $leadA = Lead::withoutGlobalScopes()->where('tenant_id', $tenantA->id)->firstOrFail();
        $leadB = Lead::withoutGlobalScopes()->where('tenant_id', $tenantB->id)->firstOrFail();

        $this->assertSame('Tenant A Person', $leadA->full_name);
        $this->assertSame('Tenant B Person', $leadB->full_name);
        $this->assertNotSame($leadA->id, $leadB->id);
    }

    public function test_idempotent_retry_does_not_duplicate_ask_count(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Alpha Care fee', 'Fee is INR 21500.');
        $this->alias($tenant, 'Alpha Care', 'alpha care');
        $token = $this->widgetSessionToken($key);
        $requestId = (string) str()->uuid();

        $this->postMessage($token, 'Alpha Care fee', $requestId);
        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $askBefore = (int) ($lead->metadata[ProgressiveLeadQualificationService::META_KEY]['asked']['full_name']['ask_count'] ?? 0);

        $this->postMessage($token, 'Alpha Care fee', $requestId);
        $lead->refresh();
        $askAfter = (int) ($lead->metadata[ProgressiveLeadQualificationService::META_KEY]['asked']['full_name']['ask_count'] ?? 0);

        $this->assertSame($askBefore, $askAfter);
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, Message::withoutGlobalScopes()->where('role', MessageRole::Visitor->value)->where('tenant_id', $tenant->id)->count());
    }

    public function test_optional_email_not_required_for_contact_ready(): void
    {
        config(['leads.progressive.email_required' => false]);
        config(['leads.progressive.contact_ready_fields' => ['full_name', 'mobile']]);

        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Alpha Care fee', 'Fee is INR 21500.');
        $this->alias($tenant, 'Alpha Care', 'alpha care');
        $token = $this->widgetSessionToken($key);

        $this->postMessage($token, 'Alpha Care fee');
        $this->postMessage($token, 'My name is Rahul Sharma');
        $this->postMessage($token, 'My mobile is 9876543210');

        $lead = Lead::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $pq = $lead->metadata[ProgressiveLeadQualificationService::META_KEY] ?? [];
        $this->assertTrue((bool) ($pq['contact_ready'] ?? false));
        $this->assertNull($lead->email);
    }

    public function test_roman_hindi_qualification_wording(): void
    {
        ['tenant' => $tenant, 'user' => $owner, 'key' => $key] = $this->createWidgetReadyTenant();
        $this->configureTenantAi($tenant, $owner);
        $this->publishFaq($tenant, $owner, 'Beta Health fee', 'Fee is INR 10900.');
        $this->alias($tenant, 'Beta Health', 'cch');
        $token = $this->widgetSessionToken($key);

        $response = $this->postMessage($token, 'Mujhe cch ka fee batao');
        $body = (string) $response->json('reply.body');

        $this->assertTrue(
            str_contains($body, 'Aapka naam')
            || str_contains($body, 'naam kya')
            || str_contains(strtolower($body), 'name'),
            'Expected qualification question, got: '.$body,
        );
    }
}
