<?php

namespace Tests\Feature\Tenancy;

use App\Enums\Leads\LeadSource;
use App\Enums\Tenancy\TenantRole;
use App\Models\KnowledgeItem;
use App\Models\Lead;
use App\Models\WidgetKey;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Leads\LeadCreationService;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantSiteService;
use App\Services\Widget\WidgetKeyService;
use App\Services\Widget\WidgetSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TenantSiteOwnershipConstraintTest extends TestCase
{
    use RefreshDatabase;

    public function test_widget_key_rejects_foreign_tenant_site_before_write(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB] = $this->createWidgetReadyTenant();
        $siteB = $tenantB->sites()->where('is_default', true)->firstOrFail();
        $before = WidgetKey::withoutGlobalScopes()->where('tenant_id', $tenantA->id)->count();

        try {
            app(WidgetKeyService::class)->create($tenantA, 'Invalid key', $ownerA, $siteB->id);
            $this->fail('Expected ownership validation failure.');
        } catch (ValidationException) {
            $this->assertSame($before, WidgetKey::withoutGlobalScopes()->where('tenant_id', $tenantA->id)->count());
        }
    }

    public function test_widget_session_rejects_foreign_site_before_creating_records(): void
    {
        ['tenant' => $tenantA, 'key' => $keyA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB] = $this->createWidgetReadyTenant();
        $siteB = $tenantB->sites()->where('is_default', true)->firstOrFail();

        $this->expectException(ValidationException::class);
        app(WidgetSessionService::class)->start($tenantA, $keyA, '127.0.0.1', tenantSite: $siteB);
    }

    public function test_lead_and_knowledge_services_reject_foreign_site_ids(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createTenantWithMember(role: TenantRole::Owner);
        ['tenant' => $tenantB] = $this->createWidgetReadyTenant();
        $siteB = $tenantB->sites()->where('is_default', true)->firstOrFail();

        try {
            app(LeadCreationService::class)->create($tenantA, LeadSource::Manual, [
                'full_name' => 'Cross tenant lead',
                'tenant_site_id' => $siteB->id,
            ], $ownerA);
            $this->fail('Expected lead ownership failure.');
        } catch (ValidationException) {
            $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $tenantA->id)->count());
        }

        $this->withTenantContext($ownerA, $tenantA);

        try {
            app(KnowledgeItemService::class)->createDraft($tenantA, [
                'type' => 'faq',
                'title' => 'Cross tenant knowledge',
                'body' => 'Must not be written.',
                'tenant_site_id' => $siteB->id,
            ], $ownerA);
            $this->fail('Expected knowledge ownership failure.');
        } catch (ValidationException) {
            $this->assertSame(0, KnowledgeItem::withoutGlobalScopes()->where('tenant_id', $tenantA->id)->count());
        }
    }

    public function test_same_tenant_site_and_tenant_global_knowledge_remain_valid(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $site = $tenant->sites()->where('is_default', true)->firstOrFail();
        $this->withTenantContext($owner, $tenant);
        $service = app(KnowledgeItemService::class);

        $siteItem = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => 'Site item',
            'body' => 'Site-owned content.',
            'tenant_site_id' => $site->id,
        ], $owner);
        $globalItem = $service->createDraft($tenant, [
            'type' => 'faq',
            'title' => 'Global item',
            'body' => 'Tenant-wide content.',
        ], $owner);

        $this->assertSame($site->id, $siteItem->tenant_site_id);
        $this->assertNull($globalItem->tenant_site_id);
    }

    public function test_poisoned_widget_key_site_pair_is_not_lazily_reassigned(): void
    {
        ['tenant' => $tenantA, 'user' => $ownerA] = $this->createTenantWithMember(role: TenantRole::Owner);
        ['tenant' => $tenantB] = $this->createWidgetReadyTenant();
        $siteB = $tenantB->sites()->where('is_default', true)->firstOrFail();
        app(TenantContext::class)->clear();
        $key = WidgetKey::query()->forceCreate([
            'tenant_id' => $tenantA->id,
            'tenant_site_id' => null,
            'public_key' => 'wk_poisoned_'.str()->random(20),
            'name' => 'Poisoned',
            'status' => 'active',
            'created_by' => $ownerA->id,
        ]);
        $key->tenant_site_id = $siteB->id;

        $this->expectException(ValidationException::class);
        app(TenantSiteService::class)->resolveForWidgetKey($key);
    }
}
