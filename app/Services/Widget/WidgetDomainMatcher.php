<?php

namespace App\Services\Widget;

use App\Enums\Tenancy\TenantSiteStatus;
use App\Enums\Tenancy\TenantSiteVerificationStatus;
use App\Enums\Widget\TenantDomainStatus;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantSite;
use App\Models\TenantSiteDomain;
use Illuminate\Database\Eloquent\Builder;

class WidgetDomainMatcher
{
    public function __construct(
        private readonly OriginValidator $originValidator,
    ) {}

    public function canonicalHost(?string $origin, ?string $referer = null): ?string
    {
        $host = $this->originValidator->extractOriginDomain($origin, $referer);

        if ($host === null) {
            return null;
        }

        return $this->originValidator->normalizeDomain($host);
    }

    public function isAllowedForTenant(Tenant $tenant, string $originDomain, ?string $fullOrigin = null): bool
    {
        if ($fullOrigin !== null && $this->originValidator->isAllowedLocalOrigin($fullOrigin)) {
            return true;
        }

        $canonical = $this->originValidator->normalizeDomain($originDomain);

        return $this->tenantHasVerifiedDomain($tenant, $canonical)
            || $this->tenantHasVerifiedSiteDomain($tenant, $canonical);
    }

    public function isAllowedForSite(TenantSite $site, string $originDomain, ?string $fullOrigin = null): bool
    {
        if ($fullOrigin !== null && $this->originValidator->isAllowedLocalOrigin($fullOrigin)) {
            return true;
        }

        if (! $site->allowsWidgetUse()) {
            return false;
        }

        $canonical = $this->originValidator->normalizeDomain($originDomain);

        if ($this->siteHasVerifiedDomain($site, $canonical)) {
            return true;
        }

        if ($site->is_default) {
            return $this->tenantHasVerifiedDomain($site->tenant, $canonical);
        }

        return false;
    }

    public function isVerifiedForAnyTenant(string $originDomain): bool
    {
        $canonical = $this->originValidator->normalizeDomain($originDomain);

        return $this->domainVerifiedGlobally($canonical);
    }

    public function isVerifiedForSite(TenantSite $site, string $originDomain): bool
    {
        $canonical = $this->originValidator->normalizeDomain($originDomain);

        return $this->siteHasVerifiedDomain($site, $canonical);
    }

    public function findVerifiedSiteDomain(string $originDomain): ?TenantSiteDomain
    {
        $canonical = $this->originValidator->normalizeDomain($originDomain);

        return TenantSiteDomain::query()
            ->where('verification_status', TenantSiteVerificationStatus::Verified->value)
            ->where('normalized_domain', $canonical)
            ->whereHas('site', fn (Builder $query) => $this->scopeOperationalSites($query))
            ->first();
    }

    public function originBelongsToAnotherTenant(TenantSite $expectedSite, string $originDomain): bool
    {
        $canonical = $this->originValidator->normalizeDomain($originDomain);

        if ($canonical === '') {
            return false;
        }

        if ($this->findCrossTenantSiteDomain($expectedSite, $canonical) !== null) {
            return true;
        }

        return TenantDomain::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', '!=', $expectedSite->tenant_id)
            ->where('status', TenantDomainStatus::Verified->value)
            ->where(function ($query) use ($canonical): void {
                $query->where('domain', $canonical)
                    ->orWhere('domain', 'www.'.$canonical);
            })
            ->exists();
    }

    public function findCrossTenantSiteDomain(TenantSite $expectedSite, string $originDomain): ?TenantSiteDomain
    {
        $canonical = $this->originValidator->normalizeDomain($originDomain);

        return TenantSiteDomain::query()
            ->where('verification_status', TenantSiteVerificationStatus::Verified->value)
            ->where('normalized_domain', $canonical)
            ->whereHas('site', fn (Builder $query) => $query
                ->withoutGlobalScopes()
                ->where('tenant_id', '!=', $expectedSite->tenant_id))
            ->first();
    }

    private function domainVerifiedGlobally(string $canonical): bool
    {
        if ($canonical === '') {
            return false;
        }

        if (TenantSiteDomain::query()
            ->where('verification_status', TenantSiteVerificationStatus::Verified->value)
            ->where('normalized_domain', $canonical)
            ->whereHas('site', fn (Builder $query) => $this->scopeOperationalSites($query))
            ->exists()) {
            return true;
        }

        return TenantDomain::query()
            ->withoutGlobalScopes()
            ->where('status', TenantDomainStatus::Verified->value)
            ->where(function ($query) use ($canonical): void {
                $query->where('domain', $canonical)
                    ->orWhere('domain', 'www.'.$canonical);
            })
            ->exists();
    }

    private function tenantHasVerifiedDomain(Tenant $tenant, string $canonical): bool
    {
        if ($canonical === '') {
            return false;
        }

        return TenantDomain::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('status', TenantDomainStatus::Verified->value)
            ->where(function ($query) use ($canonical): void {
                $query->where('domain', $canonical)
                    ->orWhere('domain', 'www.'.$canonical);
            })
            ->exists();
    }

    private function tenantHasVerifiedSiteDomain(Tenant $tenant, string $canonical): bool
    {
        if ($canonical === '') {
            return false;
        }

        return TenantSiteDomain::query()
            ->where('verification_status', TenantSiteVerificationStatus::Verified->value)
            ->where('normalized_domain', $canonical)
            ->whereHas('site', fn (Builder $query) => $this->scopeOperationalSites(
                $query->withoutGlobalScopes()->where('tenant_id', $tenant->id),
            ))
            ->exists();
    }

    private function siteHasVerifiedDomain(TenantSite $site, string $canonical): bool
    {
        if ($canonical === '') {
            return false;
        }

        return $site->domains()
            ->where('verification_status', TenantSiteVerificationStatus::Verified->value)
            ->where('normalized_domain', $canonical)
            ->exists();
    }

    /**
     * @param  Builder<TenantSite>  $query
     * @return Builder<TenantSite>
     */
    private function scopeOperationalSites(Builder $query): Builder
    {
        return $query
            ->where('status', TenantSiteStatus::Active->value)
            ->where('verification_status', TenantSiteVerificationStatus::Verified->value)
            ->whereNull('deleted_at');
    }
}
