<?php

namespace App\Services\Tenancy;

use App\Models\Tenant;
use App\Models\TenantSite;
use Illuminate\Validation\ValidationException;

class TenantSiteLimitService
{
    public function __construct(
        private readonly EntitlementSiteResolver $entitlements,
    ) {}

    public function allowedSiteCount(Tenant $tenant): ?int
    {
        return $this->entitlements->maxSites($tenant);
    }

    public function activeSiteCount(Tenant $tenant): int
    {
        return TenantSite::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', [
                \App\Enums\Tenancy\TenantSiteStatus::Active->value,
                \App\Enums\Tenancy\TenantSiteStatus::PendingVerification->value,
            ])
            ->count();
    }

    public function canCreateSite(Tenant $tenant): bool
    {
        $limit = $this->allowedSiteCount($tenant);

        if ($limit === null) {
            return true;
        }

        return $this->activeSiteCount($tenant) < $limit;
    }

    public function assertCanCreateSite(Tenant $tenant): void
    {
        if ($this->canCreateSite($tenant)) {
            return;
        }

        throw ValidationException::withMessages([
            'site' => $this->upgradeMessage($tenant),
        ]);
    }

    public function upgradeMessage(Tenant $tenant): string
    {
        $limit = $this->allowedSiteCount($tenant) ?? 1;

        return "Your current plan allows {$limit} website/app. Please upgrade to add another website or app.";
    }
}
