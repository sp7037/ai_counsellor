<?php

namespace App\Services\Tenancy;

use App\Enums\Audit\AuditAction;
use App\Enums\Tenancy\TenantSiteDomainType;
use App\Enums\Tenancy\TenantSiteVerificationStatus;
use App\Models\TenantSite;
use App\Models\TenantSiteDomain;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Widget\OriginValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TenantSiteDomainService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly OriginValidator $originValidator,
        private readonly EntitlementSiteResolver $entitlements,
    ) {}

    public function add(TenantSite $site, string $domain, User $actor, bool $primary = false): TenantSiteDomain
    {
        $normalized = $this->originValidator->normalizeDomain($domain);

        if ($normalized === '') {
            throw ValidationException::withMessages(['domain' => 'Enter a valid domain without wildcards.']);
        }

        if ($site->domains()->where('normalized_domain', $normalized)->exists()) {
            throw ValidationException::withMessages(['domain' => 'This domain is already registered for this site.']);
        }

        $existsOnOtherSite = TenantSiteDomain::query()
            ->where('normalized_domain', $normalized)
            ->where('tenant_site_id', '!=', $site->id)
            ->whereHas('site', fn ($query) => $query
                ->withoutGlobalScopes()
                ->where('tenant_id', $site->tenant_id))
            ->exists();

        if ($existsOnOtherSite) {
            throw ValidationException::withMessages(['domain' => 'This domain is already registered for another site in your organisation.']);
        }

        $this->assertDomainLimit($site);

        return DB::transaction(function () use ($site, $domain, $normalized, $actor, $primary): TenantSiteDomain {
            $record = $site->domains()->create([
                'domain' => $domain,
                'normalized_domain' => $normalized,
                'type' => $primary ? TenantSiteDomainType::Primary->value : TenantSiteDomainType::Alias->value,
                'verification_status' => TenantSiteVerificationStatus::Unverified->value,
                'verification_token' => 'domain_verify_'.str()->lower(str()->random(32)),
            ]);

            if ($primary) {
                $site->update(['primary_domain' => $normalized]);
            }

            $this->auditLogger->log(
                AuditAction::TenantSiteDomainAdded,
                $record,
                $site->tenant_id,
                ['domain' => $normalized, 'tenant_site_uuid' => $site->uuid],
                $actor,
            );

            return $record;
        });
    }

    public function verify(TenantSiteDomain $domain, User $actor): TenantSiteDomain
    {
        return DB::transaction(function () use ($domain, $actor): TenantSiteDomain {
            $domain->update([
                'verification_status' => TenantSiteVerificationStatus::Verified->value,
                'verified_at' => now(),
            ]);

            $site = $domain->site;

            if ($site->verification_status !== TenantSiteVerificationStatus::Verified) {
                $site->update([
                    'verification_status' => TenantSiteVerificationStatus::Verified->value,
                    'verification_method' => \App\Enums\Tenancy\TenantSiteVerificationMethod::ManualAdmin->value,
                    'verified_at' => now(),
                    'status' => \App\Enums\Tenancy\TenantSiteStatus::Active->value,
                ]);
            }

            $this->auditLogger->log(
                AuditAction::TenantSiteDomainVerified,
                $domain,
                $site->tenant_id,
                ['domain' => $domain->normalized_domain],
                $actor,
            );

            return $domain->fresh();
        });
    }

    public function markBlocked(TenantSiteDomain $domain): void
    {
        $domain->update(['last_blocked_at' => now()]);
    }

    private function assertDomainLimit(TenantSite $site): void
    {
        $limit = $this->entitlements->maxVerifiedDomainsPerSite($site->tenant);

        if ($limit === null) {
            return;
        }

        $verifiedCount = $site->domains()
            ->where('verification_status', TenantSiteVerificationStatus::Verified->value)
            ->count();

        if ($verifiedCount >= $limit) {
            throw ValidationException::withMessages([
                'domain' => "Your plan allows {$limit} verified domains per site.",
            ]);
        }
    }
}
