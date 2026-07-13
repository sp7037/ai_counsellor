<?php

namespace App\Services\Tenancy;

use App\Enums\Billing\PlanFeature;
use App\Models\Tenant;
use App\Services\Billing\EntitlementResolver;

class EntitlementSiteResolver
{
    public function __construct(
        private readonly EntitlementResolver $entitlements,
    ) {}

    public function maxSites(Tenant $tenant): ?int
    {
        if (! $this->entitlements->check($tenant, PlanFeature::MaxSites)->isAllowed()) {
            return 1;
        }

        return $this->entitlements->featureLimit($tenant, PlanFeature::MaxSites);
    }

    public function maxVerifiedDomainsPerSite(Tenant $tenant): ?int
    {
        if (! $this->entitlements->check($tenant, PlanFeature::MaxVerifiedDomainsPerSite)->isAllowed()) {
            return null;
        }

        $limit = $this->entitlements->featureLimit($tenant, PlanFeature::MaxVerifiedDomainsPerSite);

        return $limit === 0 ? null : $limit;
    }

    public function multiSiteManagementEnabled(Tenant $tenant): bool
    {
        return $this->entitlements->check($tenant, PlanFeature::MultiSiteManagement)->isAllowed();
    }
}
