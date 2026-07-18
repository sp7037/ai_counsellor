<?php

namespace App\Services\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Configuration\TenantConfigurationResolver;
use App\Services\Widget\WidgetKeyService;
use Illuminate\Support\Facades\DB;

class FreshTenantProvisioningService
{
    public function __construct(
        private readonly TenantSiteBackfillService $siteBackfill,
        private readonly TenantConfigurationResolver $configuration,
        private readonly WidgetKeyService $widgetKeys,
    ) {}

    public function provision(Tenant $tenant, ?User $actor = null): Tenant
    {
        return DB::transaction(function () use ($tenant, $actor): Tenant {
            $lockedTenant = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();

            if (blank($lockedTenant->uuid) || blank($lockedTenant->slug)) {
                throw new \RuntimeException('A tenant UUID and slug are required before provisioning.');
            }

            $site = $this->siteBackfill->ensureDefaultSite($lockedTenant);
            $this->configuration->settings($lockedTenant);
            $this->configuration->widgetSettings($lockedTenant);
            $this->configuration->ensureDefaultOfficeHours($lockedTenant);
            $this->widgetKeys->ensureActiveForSite($lockedTenant, $site, $actor);

            return $lockedTenant->fresh([
                'defaultSite',
                'settings',
                'widgetSettings',
                'officeHours',
                'widgetKeys',
            ]);
        });
    }
}
