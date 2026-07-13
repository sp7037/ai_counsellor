<?php

namespace App\Services\Tenancy;

use App\Enums\Tenancy\TenantSiteDomainType;
use App\Enums\Tenancy\TenantSiteStatus;
use App\Enums\Tenancy\TenantSiteType;
use App\Enums\Tenancy\TenantSiteVerificationStatus;
use App\Enums\Tenancy\TenantSiteVerificationMethod;
use App\Enums\Widget\TenantDomainStatus;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantSite;
use App\Models\TenantSiteDomain;
use App\Models\WidgetKey;
use App\Models\WidgetSession;
use App\Services\Widget\OriginValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TenantSiteBackfillService
{
    public function __construct(
        private readonly OriginValidator $originValidator,
    ) {}

    public function backfillAll(): void
    {
        Tenant::query()->orderBy('id')->chunkById(100, function ($tenants): void {
            foreach ($tenants as $tenant) {
                $this->backfillTenant($tenant);
            }
        });
    }

    public function backfillTenant(Tenant $tenant): TenantSite
    {
        $existing = TenantSite::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_default', true)
            ->first();

        if ($existing !== null) {
            $this->ensureSingleDefaultSite($tenant, $existing);

            return $existing;
        }

        try {
            return DB::transaction(function () use ($tenant): TenantSite {
                $primaryDomain = $this->resolvePrimaryDomain($tenant);

                $site = TenantSite::query()->create([
                    'tenant_id' => $tenant->id,
                    'name' => $tenant->name,
                    'type' => TenantSiteType::Website->value,
                    'primary_domain' => $primaryDomain,
                    'status' => TenantSiteStatus::Active->value,
                    'verification_status' => TenantSiteVerificationStatus::Verified->value,
                    'verification_method' => TenantSiteVerificationMethod::ManualAdmin->value,
                    'verified_at' => now(),
                    'is_default' => true,
                ]);

                $this->ensureSingleDefaultSite($tenant, $site);
                $this->syncLegacyDomains($tenant, $site);
                $this->linkExistingRecords($tenant, $site);

                return $site;
            });
        } catch (\Throwable $exception) {
            Log::error('Tenant site backfill failed.', [
                'tenant_id' => $tenant->id,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    public function ensureDefaultSite(Tenant $tenant): TenantSite
    {
        $site = TenantSite::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_default', true)
            ->first();

        return $site ?? $this->backfillTenant($tenant);
    }

    private function ensureSingleDefaultSite(Tenant $tenant, TenantSite $defaultSite): void
    {
        TenantSite::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_default', true)
            ->where('id', '!=', $defaultSite->id)
            ->update(['is_default' => false]);
    }

    private function resolvePrimaryDomain(Tenant $tenant): ?string
    {
        $domain = TenantDomain::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('status', TenantDomainStatus::Verified->value)
            ->orderBy('id')
            ->value('domain');

        return $domain ? $this->originValidator->normalizeDomain($domain) : null;
    }

    private function syncLegacyDomains(Tenant $tenant, TenantSite $site): void
    {
        TenantDomain::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->each(function (TenantDomain $legacyDomain) use ($site): void {
                $normalized = $this->originValidator->normalizeDomain($legacyDomain->domain);

                if ($normalized === '') {
                    return;
                }

                $verified = $legacyDomain->status === TenantDomainStatus::Verified;
                $type = $site->primary_domain === null || $site->primary_domain === $normalized
                    ? TenantSiteDomainType::Primary->value
                    : TenantSiteDomainType::Alias->value;

                TenantSiteDomain::query()->updateOrCreate(
                    [
                        'tenant_site_id' => $site->id,
                        'normalized_domain' => $normalized,
                    ],
                    [
                        'domain' => $legacyDomain->domain,
                        'type' => $type,
                        'verification_status' => $verified
                            ? TenantSiteVerificationStatus::Verified->value
                            : TenantSiteVerificationStatus::Unverified->value,
                        'verified_at' => $verified ? ($legacyDomain->verified_at ?? now()) : null,
                    ],
                );
            });
    }

    private function linkExistingRecords(Tenant $tenant, TenantSite $site): void
    {
        WidgetKey::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNull('tenant_site_id')
            ->update(['tenant_site_id' => $site->id]);

        WidgetSession::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('tenant_site_id')
            ->update(['tenant_site_id' => $site->id]);

        Conversation::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNull('tenant_site_id')
            ->update(['tenant_site_id' => $site->id]);

        Lead::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->whereNull('tenant_site_id')
            ->update(['tenant_site_id' => $site->id]);
    }
}
