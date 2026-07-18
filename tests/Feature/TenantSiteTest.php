<?php

namespace Tests\Feature;

use App\Enums\Billing\PlanFeature;
use App\Enums\Tenancy\MembershipStatus;
use App\Enums\Tenancy\TenantRole;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\TenantEntitlementOverride;
use App\Models\TenantMembership;
use App\Models\TenantSite;
use App\Models\TenantSiteAccessLog;
use App\Models\User;
use App\Models\WidgetKey;
use App\Services\Leads\LeadDirectoryService;
use App\Services\Tenancy\TenantSiteBackfillService;
use App\Services\Tenancy\TenantSiteCounsellorService;
use App\Services\Tenancy\TenantSiteDomainService;
use App\Services\Tenancy\TenantSiteLimitService;
use App\Services\Tenancy\TenantSiteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantSiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_single_domain_tenant_widget_still_works_after_migration(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->createWidgetReadyTenant();

        $response = $this->postJson('/widget/v1/session', [
            'widget_key' => $key->public_key,
        ], [
            'Origin' => 'http://127.0.0.1:8000',
        ]);

        $response->assertOk()->assertJsonStructure(['session_token', 'conversation_uuid']);
    }

    public function test_default_tenant_site_is_created_for_existing_tenants(): void
    {
        ['tenant' => $tenant] = $this->createTenantWithMember();

        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $site = TenantSite::query()->where('tenant_id', $tenant->id)->where('is_default', true)->first();

        $this->assertNotNull($site);
        $this->assertSame($tenant->name, $site->name);
    }

    public function test_tenant_with_plan_limit_one_cannot_create_second_active_site(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->createTenantWithSubscription('starter');
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        app(TenantSiteService::class)->create($tenant, [
            'name' => 'Second site',
            'type' => 'website',
            'primary_domain' => 'second.example.com',
        ], $user);
    }

    public function test_super_admin_can_increase_allowed_site_limit(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->createTenantWithMember(role: TenantRole::Owner);
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenant->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 3,
            'reason' => 'Platform override',
            'created_by' => $user->id,
        ]);

        $limit = app(TenantSiteLimitService::class)->allowedSiteCount($tenant->fresh());

        $this->assertSame(3, $limit);
    }

    public function test_tenant_can_create_second_site_after_limit_increase(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->createTenantWithMember(role: TenantRole::Owner);
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenant->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 2,
            'reason' => 'Platform override',
            'created_by' => $user->id,
        ]);

        $site = app(TenantSiteService::class)->create($tenant, [
            'name' => 'Second site',
            'type' => 'website',
            'primary_domain' => 'second.example.com',
        ], $user);

        $this->assertSame('Second site', $site->name);
        $this->assertSame(2, TenantSite::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_widget_request_from_verified_domain_succeeds(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'key' => $key] = $this->createWidgetReadyTenant();

        $site = $tenant->sites()->where('is_default', true)->first();
        app(TenantSiteDomainService::class)->add($site, 'verified.example.com', $user, primary: true);
        $domain = $site->domains()->where('normalized_domain', 'verified.example.com')->first();
        app(TenantSiteDomainService::class)->verify($domain, $user);

        $response = $this->postJson('/widget/v1/session', [
            'widget_key' => $key->public_key,
        ], [
            'Origin' => 'https://verified.example.com',
        ]);

        $response->assertOk();
    }

    public function test_widget_request_from_unverified_domain_fails(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'key' => $key] = $this->createWidgetReadyTenant();

        $site = app(TenantSiteService::class)->create($tenant, [
            'name' => 'New site',
            'type' => 'website',
            'primary_domain' => 'unverified.example.com',
        ], $user);

        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenant->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 5,
            'created_by' => $user->id,
        ]);

        $newKey = WidgetKey::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $site->id,
            'public_key' => 'wk_test_'.str()->random(24),
            'name' => 'Site key',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->postJson('/widget/v1/session', [
            'widget_key' => $newKey->public_key,
        ], [
            'Origin' => 'https://unverified.example.com',
        ])->assertForbidden();
    }

    public function test_widget_request_from_domain_belonging_to_another_tenant_fails(): void
    {
        ['tenant' => $tenantA, 'user' => $userA, 'key' => $keyA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $userB] = $this->createWidgetReadyTenant();

        $siteB = $tenantB->sites()->where('is_default', true)->first();
        app(TenantSiteDomainService::class)->add($siteB, 'tenant-b-only.example.com', $userB, primary: true);
        $domain = $siteB->domains()->where('normalized_domain', 'tenant-b-only.example.com')->first();
        app(TenantSiteDomainService::class)->verify($domain, $userB);

        $this->postJson('/widget/v1/session', [
            'widget_key' => $keyA->public_key,
        ], [
            'Origin' => 'https://tenant-b-only.example.com',
        ])->assertForbidden();
    }

    public function test_cors_allows_only_verified_origin(): void
    {
        ['key' => $key] = $this->createWidgetReadyTenant();

        $this->call('OPTIONS', '/widget/v1/session', [], [], [], [
            'HTTP_ORIGIN' => 'http://127.0.0.1:8000',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertNoContent();

        $this->call('OPTIONS', '/widget/v1/session', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertForbidden();
    }

    public function test_lead_created_from_widget_stores_tenant_site_id(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->createWidgetReadyTenant();
        $token = $this->widgetSessionToken($key);

        $this->postJson('/widget/v1/leads', [
            'full_name' => 'Site Lead',
            'mobile' => '9876543210',
            'capture_event_uuid' => (string) str()->uuid(),
        ], [
            'Authorization' => 'Bearer '.$token,
            'Origin' => 'http://127.0.0.1:8000',
        ])->assertOk();

        $lead = Lead::query()->where('tenant_id', $tenant->id)->where('full_name', 'Site Lead')->first();

        $this->assertNotNull($lead?->tenant_site_id);
    }

    public function test_conversation_created_from_widget_stores_tenant_site_id(): void
    {
        ['tenant' => $tenant, 'key' => $key] = $this->createWidgetReadyTenant();

        $this->postJson('/widget/v1/session', [
            'widget_key' => $key->public_key,
        ], [
            'Origin' => 'http://127.0.0.1:8000',
        ])->assertOk();

        $conversation = Conversation::query()->where('tenant_id', $tenant->id)->latest('id')->first();

        $this->assertNotNull($conversation?->tenant_site_id);
    }

    public function test_tenant_lead_list_can_filter_by_site(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->createTenantWithMember(role: TenantRole::Owner);
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $defaultSite = $tenant->sites()->where('is_default', true)->first();

        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenant->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 2,
            'created_by' => $user->id,
        ]);

        $secondSite = app(TenantSiteService::class)->create($tenant, [
            'name' => 'Site B',
            'type' => 'website',
            'primary_domain' => 'site-b.example.com',
        ], $user);

        Lead::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $defaultSite->id,
            'full_name' => 'Lead A',
            'source' => 'manual',
        ]);

        Lead::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $secondSite->id,
            'full_name' => 'Lead B',
            'source' => 'manual',
        ]);

        $filtered = app(LeadDirectoryService::class)->paginateForTenant($tenant, null, [
            'tenant_site_id' => $secondSite->id,
        ]);

        $this->assertSame(1, $filtered->total());
        $this->assertSame('Lead B', $filtered->items()[0]->full_name);
    }

    public function test_counsellor_assigned_to_site_a_cannot_see_site_b_conversations(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createTenantWithMember(role: TenantRole::Owner);
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $siteA = $tenant->sites()->where('is_default', true)->first();

        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenant->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 2,
            'created_by' => $owner->id,
        ]);

        $siteB = app(TenantSiteService::class)->create($tenant, [
            'name' => 'Site B',
            'type' => 'website',
            'primary_domain' => 'site-b.example.com',
        ], $owner);

        $counsellor = User::factory()->create();
        TenantMembership::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $counsellor->id,
            'role' => TenantRole::Staff->value,
            'status' => MembershipStatus::Active->value,
        ]);

        app(TenantSiteCounsellorService::class)->assign($siteA, $counsellor, $owner);

        $visitor = \App\Models\Visitor::query()->create([
            'tenant_id' => $tenant->id,
            'fingerprint_hash' => hash('sha256', 'site-visibility-visitor'),
        ]);

        Conversation::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $siteA->id,
            'visitor_id' => $visitor->id,
            'channel' => 'widget',
            'status' => 'open',
            'mode' => 'ai',
            'started_at' => now(),
        ]);

        Conversation::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $siteB->id,
            'visitor_id' => $visitor->id,
            'channel' => 'widget',
            'status' => 'open',
            'mode' => 'ai',
            'started_at' => now(),
        ]);

        $visible = Conversation::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('tenant_site_id', app(TenantSiteCounsellorService::class)->assignedSiteIdsForCounsellor($tenant, $counsellor))
            ->count();

        $this->assertSame(1, $visible);
    }

    public function test_tenant_owner_can_see_all_site_leads(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createTenantWithMember(role: TenantRole::Owner);
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $defaultSite = $tenant->sites()->where('is_default', true)->first();

        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenant->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 2,
            'created_by' => $owner->id,
        ]);

        $secondSite = app(TenantSiteService::class)->create($tenant, [
            'name' => 'Site B',
            'type' => 'website',
            'primary_domain' => 'site-b.example.com',
        ], $owner);

        Lead::query()->create(['tenant_id' => $tenant->id, 'tenant_site_id' => $defaultSite->id, 'full_name' => 'A', 'source' => 'manual']);
        Lead::query()->create(['tenant_id' => $tenant->id, 'tenant_site_id' => $secondSite->id, 'full_name' => 'B', 'source' => 'manual']);

        $page = app(LeadDirectoryService::class)->paginateForTenant($tenant);

        $this->assertSame(2, $page->total());
    }

    public function test_unauthorized_domain_attempts_are_logged(): void
    {
        ['key' => $key] = $this->createWidgetReadyTenant();

        $this->postJson('/widget/v1/session', [
            'widget_key' => $key->public_key,
        ], [
            'Origin' => 'https://blocked.example.com',
        ])->assertForbidden();

        $this->assertTrue(
            TenantSiteAccessLog::query()
                ->where('normalized_domain', 'blocked.example.com')
                ->where('action', 'blocked')
                ->exists()
        );
    }

    public function test_existing_widget_keys_without_tenant_site_id_are_linked_to_default_site(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->createTenantWithMember(role: TenantRole::Owner);

        $key = WidgetKey::query()->create([
            'tenant_id' => $tenant->id,
            'public_key' => 'wk_test_'.str()->random(24),
            'name' => 'Legacy key',
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $this->assertNotNull($key->fresh()->tenant_site_id);
        $this->assertTrue(
            TenantSite::query()->where('tenant_id', $tenant->id)->where('is_default', true)->where('id', $key->fresh()->tenant_site_id)->exists()
        );
    }

    public function test_backfill_succeeds_for_tenant_without_legacy_domains(): void
    {
        ['tenant' => $tenant] = $this->createTenantWithMember();

        $site = app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $this->assertTrue($site->is_default);
        $this->assertNull($site->primary_domain);
        $this->assertSame(0, $site->domains()->count());
    }

    public function test_backfill_is_idempotent_and_keeps_single_default_site(): void
    {
        ['tenant' => $tenant] = $this->createTenantWithMember();

        app(TenantSiteBackfillService::class)->backfillTenant($tenant);
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $this->assertSame(1, TenantSite::query()->where('tenant_id', $tenant->id)->where('is_default', true)->count());
    }

    public function test_www_and_non_www_verified_domain_both_work(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'key' => $key] = $this->createWidgetReadyTenant();

        config(['widget.allow_local_origins' => false]);

        $site = $tenant->sites()->where('is_default', true)->first();
        app(TenantSiteDomainService::class)->add($site, 'srworlds.in', $user, primary: true);
        $domain = $site->domains()->where('normalized_domain', 'srworlds.in')->first();
        app(TenantSiteDomainService::class)->verify($domain, $user);

        $this->postJson('/widget/v1/session', ['widget_key' => $key->public_key], [
            'Origin' => 'https://www.srworlds.in',
        ])->assertOk();

        $this->postJson('/widget/v1/session', ['widget_key' => $key->public_key], [
            'Origin' => 'https://srworlds.in',
        ])->assertOk();
    }

    public function test_referer_is_used_when_origin_header_is_missing(): void
    {
        ['tenant' => $tenant, 'user' => $user, 'key' => $key] = $this->createWidgetReadyTenant();

        config(['widget.allow_local_origins' => false]);

        $site = $tenant->sites()->where('is_default', true)->first();
        app(TenantSiteDomainService::class)->add($site, 'referer.example.com', $user, primary: true);
        $domain = $site->domains()->where('normalized_domain', 'referer.example.com')->first();
        app(TenantSiteDomainService::class)->verify($domain, $user);

        $this->postJson('/widget/v1/session', ['widget_key' => $key->public_key], [
            'Referer' => 'https://referer.example.com/page',
        ])->assertOk();
    }

    public function test_missing_origin_and_referer_is_rejected(): void
    {
        ['key' => $key] = $this->createWidgetReadyTenant();

        config(['widget.allow_local_origins' => false]);

        $this->postJson('/widget/v1/session', [
            'widget_key' => $key->public_key,
        ])->assertForbidden();
    }

    public function test_trial_plan_allows_only_one_active_site(): void
    {
        ['tenant' => $tenant] = $this->createTenantWithSubscription('trial');
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $this->assertSame(1, app(TenantSiteLimitService::class)->allowedSiteCount($tenant));
        $this->assertFalse(app(TenantSiteLimitService::class)->canCreateSite($tenant));
    }

    public function test_professional_plan_allows_five_active_sites(): void
    {
        ['tenant' => $tenant] = $this->createTenantWithSubscription('professional');
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $this->assertSame(5, app(TenantSiteLimitService::class)->allowedSiteCount($tenant));
    }

    public function test_enterprise_plan_allows_unlimited_sites(): void
    {
        ['tenant' => $tenant] = $this->createTenantWithSubscription('enterprise');
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $this->assertNull(app(TenantSiteLimitService::class)->allowedSiteCount($tenant));
    }

    public function test_default_site_cannot_be_suspended(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->createTenantWithMember(role: TenantRole::Owner);
        $site = app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(TenantSiteService::class)->suspend($site, $user);
    }

    public function test_counsellor_without_site_assignments_sees_all_leads(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createTenantWithMember(role: TenantRole::Owner);
        app(TenantSiteBackfillService::class)->backfillTenant($tenant);

        $counsellor = User::factory()->create();
        TenantMembership::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $counsellor->id,
            'role' => TenantRole::Staff->value,
            'status' => MembershipStatus::Active->value,
        ]);

        Lead::query()->create(['tenant_id' => $tenant->id, 'full_name' => 'A', 'source' => 'manual', 'assigned_to' => $counsellor->id]);
        Lead::query()->create(['tenant_id' => $tenant->id, 'full_name' => 'B', 'source' => 'manual', 'assigned_to' => $counsellor->id]);

        $page = app(LeadDirectoryService::class)->paginateForTenant($tenant, $counsellor);

        $this->assertSame(2, $page->total());
    }

    public function test_knowledge_search_includes_tenant_wide_and_site_specific_only(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->createWidgetReadyTenant();
        $site = $tenant->sites()->where('is_default', true)->first();

        $this->withTenantContext($user, $tenant);
        $service = app(\App\Services\Knowledge\KnowledgeItemService::class);

        $tenantWide = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => 'Tenant wide FAQ',
            'body' => 'General admission unique phrase alpha',
        ], $user);
        $service->publish($tenantWide, $user);

        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenant->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 5,
            'created_by' => $user->id,
        ]);

        $otherSite = app(TenantSiteService::class)->create($tenant, [
            'name' => 'Other',
            'type' => 'website',
            'primary_domain' => 'other.example.com',
        ], $user);

        $siteSpecific = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => 'Other site only',
            'body' => 'Other site secret beta phrase',
        ], $user);
        $siteSpecific->update(['tenant_site_id' => $otherSite->id]);
        $service->publish($siteSpecific->fresh(), $user);

        app(\App\Services\Tenancy\TenantContext::class)->clear();

        $results = app(\App\Contracts\Knowledge\KnowledgeRetrievalContract::class)
            ->searchPublished($tenant, 'unique phrase alpha', 10, $site->id);

        $this->assertNotEmpty($results);

        $otherResults = app(\App\Contracts\Knowledge\KnowledgeRetrievalContract::class)
            ->searchPublished($tenant, 'secret beta phrase', 10, $site->id);

        $this->assertEmpty($otherResults);
    }
}
