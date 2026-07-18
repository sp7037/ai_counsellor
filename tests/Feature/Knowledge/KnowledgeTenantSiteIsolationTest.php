<?php

namespace Tests\Feature\Knowledge;

use App\Contracts\Knowledge\KnowledgeRetrievalContract;
use App\Enums\Billing\PlanFeature;
use App\Models\TenantEntitlementOverride;
use App\Services\Knowledge\KnowledgeItemService;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantSiteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KnowledgeTenantSiteIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_returns_tenant_global_and_current_site_content_only(): void
    {
        ['tenant' => $tenant, 'user' => $owner] = $this->createWidgetReadyTenant();
        $siteA = $tenant->sites()->where('is_default', true)->firstOrFail();
        TenantEntitlementOverride::query()->create([
            'tenant_id' => $tenant->id,
            'feature' => PlanFeature::MaxSites->value,
            'enabled' => true,
            'limit_value' => 5,
            'created_by' => $owner->id,
        ]);
        $siteB = app(TenantSiteService::class)->create($tenant, [
            'name' => 'Site B',
            'primary_domain' => 'site-b.example',
        ], $owner);

        $this->withTenantContext($owner, $tenant);
        $service = app(KnowledgeItemService::class);
        $global = $this->publish($service, $tenant, $owner, 'Shared policy', 'Shared alpha answer');
        $forA = $this->publish($service, $tenant, $owner, 'Site A policy', 'Site alpha answer', $siteA->id);
        $forB = $this->publish($service, $tenant, $owner, 'Site B policy', 'Site beta secret', $siteB->id);
        app(TenantContext::class)->clear();

        $results = app(KnowledgeRetrievalContract::class)->searchPublished($tenant, 'alpha answer', 10, $siteA->id);
        $uuids = collect($results)->pluck('uuid');

        $this->assertTrue($uuids->contains($global->uuid));
        $this->assertTrue($uuids->contains($forA->uuid));
        $this->assertFalse($uuids->contains($forB->uuid));
        $this->assertSame([], app(KnowledgeRetrievalContract::class)->searchPublished($tenant, 'beta secret', 10, $siteA->id));
    }

    public function test_another_tenants_named_customer_knowledge_never_crosses_boundary(): void
    {
        ['tenant' => $tenantA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant();
        $siteA = $tenantA->sites()->where('is_default', true)->firstOrFail();
        $siteB = $tenantB->sites()->where('is_default', true)->firstOrFail();

        $this->withTenantContext($ownerB, $tenantB);
        $service = app(KnowledgeItemService::class);
        $this->publish($service, $tenantB, $ownerB, 'Named University Fee', 'Named University private fee is 70000.', $siteB->id);
        app(TenantContext::class)->clear();

        $this->assertSame([], app(KnowledgeRetrievalContract::class)->searchPublished(
            $tenantA,
            'named university fee 70000',
            10,
            $siteA->id,
        ));
    }

    private function publish(KnowledgeItemService $service, $tenant, $owner, string $title, string $body, ?int $siteId = null)
    {
        $item = $service->createDraft($tenant, array_filter([
            'type' => 'faq',
            'title' => $title,
            'body' => $body,
            'tenant_site_id' => $siteId,
        ], fn ($value) => $value !== null), $owner);

        return $service->publish($item, $owner);
    }
}
