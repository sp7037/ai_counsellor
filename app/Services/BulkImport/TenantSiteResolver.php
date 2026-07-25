<?php

namespace App\Services\BulkImport;

use App\Enums\Tenancy\TenantStatus;
use App\Models\Tenant;
use App\Models\TenantSettings;
use App\Models\TenantSite;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class TenantSiteResolver
{
    public function __construct(
        private readonly RowNormalizer $normalizer,
    ) {}

    /**
     * @param  array<string, string|null>  $tenantConfigRow
     * @return array{tenant: Tenant, resolution: array<string, mixed>}
     */
    public function resolveTenantWithMeta(
        ?string $tenantOption,
        array $tenantConfigRow,
        bool $ensureTenant,
        bool $dryRun = false,
    ): array {
        if ($ensureTenant && ! app()->environment('local', 'testing')) {
            throw new RuntimeException('--ensure-tenant is allowed only when APP_ENV=local or testing.');
        }

        if ($tenantOption === null || trim($tenantOption) === '') {
            throw new RuntimeException('--tenant is required and must resolve to an existing tenant.');
        }

        $matches = $this->findTenantMatches($tenantOption);

        if ($matches->count() > 1) {
            throw new RuntimeException(
                'Ambiguous tenant match for "'.$tenantOption.'". Refusing to import.',
            );
        }

        if ($matches->count() === 1) {
            $tenant = $matches->first();

            return [
                'tenant' => $tenant,
                'resolution' => $this->tenantResolutionPayload($tenant, true, $tenantOption),
            ];
        }

        // Fall back to tenant_config.csv identifiers only for matching, never for blind create.
        foreach (array_filter([
            $tenantConfigRow['tenant_code'] ?? null,
            $tenantConfigRow['tenant_name'] ?? null,
        ]) as $candidate) {
            if (strcasecmp((string) $candidate, (string) $tenantOption) === 0) {
                continue;
            }

            $configMatches = $this->findTenantMatches((string) $candidate);
            if ($configMatches->count() === 1) {
                $tenant = $configMatches->first();

                return [
                    'tenant' => $tenant,
                    'resolution' => $this->tenantResolutionPayload($tenant, true, (string) $candidate),
                ];
            }
            if ($configMatches->count() > 1) {
                throw new RuntimeException('Ambiguous tenant match via tenant_config.csv. Refusing to import.');
            }
        }

        if ($ensureTenant && app()->environment('local', 'testing')) {
            $tenant = $this->createLocalTenant($tenantConfigRow, $tenantOption, $dryRun);

            return [
                'tenant' => $tenant,
                'resolution' => array_merge(
                    $this->tenantResolutionPayload($tenant, false, $tenantOption),
                    ['created_local' => ! $dryRun, 'dry_run_virtual' => $dryRun],
                ),
            ];
        }

        throw new RuntimeException(
            'Unable to match tenant "'.$tenantOption.'". Production imports must not create tenants.',
        );
    }

    /**
     * @param  array<string, string|null>  $tenantConfigRow
     */
    public function resolveTenant(
        ?string $tenantOption,
        array $tenantConfigRow,
        bool $ensureTenant,
        bool $dryRun = false,
    ): Tenant {
        return $this->resolveTenantWithMeta($tenantOption, $tenantConfigRow, $ensureTenant, $dryRun)['tenant'];
    }

    /**
     * @param  list<array<string, string|null>>  $siteRows
     * @return array{site: TenantSite, resolution: array<string, mixed>}
     */
    public function resolveSiteWithMeta(Tenant $tenant, ?string $siteOption, array $siteRows): array
    {
        if ($siteOption === null || trim($siteOption) === '') {
            throw new RuntimeException('--site is required and must resolve to an existing tenant site.');
        }

        $matches = $this->findSiteMatches($tenant, $siteOption);

        if ($matches->count() > 1) {
            throw new RuntimeException('Ambiguous site match for "'.$siteOption.'" within tenant. Refusing to import.');
        }

        if ($matches->count() === 1) {
            $site = $matches->first();
            $this->assertSiteBelongsToTenant($tenant, $site);

            return [
                'site' => $site,
                'resolution' => $this->siteResolutionPayload($site, $siteOption, true),
            ];
        }

        // Allow site creation via sites.csv importer when site not yet present —
        // but production dry-run/commit with --site must fail if site cannot be resolved
        // unless sites.csv will create it in the same run. For strict production readiness,
        // missing site is an error when not found after sites import.
        throw new RuntimeException(
            'Site "'.$siteOption.'" was not found for the resolved tenant. Refusing to import.',
        );
    }

    /**
     * Soft resolve used before sites.csv import (may return null).
     *
     * @param  list<array<string, string|null>>  $siteRows
     */
    public function tryResolveSite(Tenant $tenant, ?string $siteOption, array $siteRows): ?TenantSite
    {
        if ($siteOption === null || trim($siteOption) === '') {
            return null;
        }

        $matches = $this->findSiteMatches($tenant, $siteOption);
        if ($matches->count() === 1) {
            $site = $matches->first();
            $this->assertSiteBelongsToTenant($tenant, $site);

            return $site;
        }

        if ($matches->count() > 1) {
            throw new RuntimeException('Ambiguous site match for "'.$siteOption.'" within tenant. Refusing to import.');
        }

        return null;
    }

    /**
     * @param  list<array<string, string|null>>  $siteRows
     */
    public function resolveSite(Tenant $tenant, ?string $siteOption, array $siteRows): TenantSite
    {
        $existing = $this->tryResolveSite($tenant, $siteOption, $siteRows);
        if ($existing !== null) {
            return $existing;
        }

        // Fallback for local first-time import when sites.csv creates the site in-run.
        foreach ($siteRows as $row) {
            $code = $this->normalizer->normalizeScalar($row['site_code'] ?? null);
            if ($code !== null && $siteOption !== null && strcasecmp($code, $siteOption) === 0) {
                throw new RuntimeException(
                    'Site "'.$siteOption.'" does not exist yet. Import sites.csv first or create the site, then re-run.',
                );
            }
        }

        throw new RuntimeException('Site "'.($siteOption ?? '').'" was not found for the resolved tenant.');
    }

    /**
     * @param  array<string, string|null>  $tenantConfigRow
     */
    public function applyTenantConfig(Tenant $tenant, array $tenantConfigRow, bool $dryRun): void
    {
        if ($tenantConfigRow === [] || ! $tenant->exists || (int) $tenant->id === 0) {
            return;
        }

        $updates = [];

        if (Schema::hasColumn('tenants', 'external_code')) {
            $externalCode = $this->normalizer->normalizeScalar($tenantConfigRow['tenant_code'] ?? null);

            // Reference-only: fill empty code when unique; never steal another tenant's code.
            if ($externalCode !== null
                && ($tenant->external_code === null || $tenant->external_code === '')
                && ! Tenant::query()
                    ->where('external_code', $externalCode)
                    ->when($tenant->id, fn ($q) => $q->where('id', '!=', $tenant->id))
                    ->exists()
            ) {
                $updates['external_code'] = $externalCode;
            }
        }

        if (($tenantConfigRow['timezone'] ?? null) && $tenant->timezone !== $tenantConfigRow['timezone']) {
            $updates['timezone'] = $tenantConfigRow['timezone'];
        }

        if (($tenantConfigRow['default_locale'] ?? null) && $tenant->locale !== $tenantConfigRow['default_locale']) {
            $updates['locale'] = $tenantConfigRow['default_locale'];
        }

        if ($updates !== [] && ! $dryRun) {
            $tenant->update($updates);
        }

        if ($dryRun) {
            return;
        }

        $settings = TenantSettings::query()->where('tenant_id', $tenant->id)->first();

        if ($settings === null) {
            $settings = new TenantSettings();
            $settings->tenant_id = $tenant->id;
        }

        $metadata = array_merge($settings->metadata ?? [], array_filter([
            'website' => $tenantConfigRow['website'] ?? null,
            'whatsapp' => $tenantConfigRow['whatsapp'] ?? null,
            'default_currency' => $tenantConfigRow['default_currency'] ?? null,
        ]));
        $settings->fill(array_filter([
            'display_name' => $tenantConfigRow['tenant_name'] ?? $settings->display_name,
            'default_locale' => $tenantConfigRow['default_locale'] ?? $settings->default_locale,
        ]));
        $settings->metadata = $metadata;
        $settings->save();
    }

    public function findSiteByCode(Tenant $tenant, ?string $siteCode): ?TenantSite
    {
        $matches = $this->findSiteMatches($tenant, (string) $siteCode);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * @return \Illuminate\Support\Collection<int, Tenant>
     */
    private function findTenantMatches(string $identifier): \Illuminate\Support\Collection
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return collect();
        }

        $matches = collect();

        if (Schema::hasColumn('tenants', 'external_code')) {
            $matches = $matches->merge(
                Tenant::query()->where('external_code', $identifier)->get()
            );
        }

        if (Str::isUuid($identifier)) {
            $matches = $matches->merge(
                Tenant::query()->where('uuid', $identifier)->get()
            );
        }

        $matches = $matches->merge(
            Tenant::query()->where('slug', $identifier)->get()
        );

        $matches = $matches->merge(
            Tenant::query()->where('name', $identifier)->get()
        );

        return $matches->unique('id')->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, TenantSite>
     */
    private function findSiteMatches(Tenant $tenant, string $siteCode): \Illuminate\Support\Collection
    {
        $siteCode = trim($siteCode);
        if ($siteCode === '') {
            return collect();
        }

        // Reject cross-tenant ownership: only search within tenant.
        $query = TenantSite::query()->where('tenant_id', $tenant->id);

        $byMeta = (clone $query)->where('metadata->site_code', $siteCode)->get();
        $byName = (clone $query)->where('name', $siteCode)->get();
        $byUuid = Str::isUuid($siteCode)
            ? (clone $query)->where('uuid', $siteCode)->get()
            : collect();

        return $byMeta->merge($byName)->merge($byUuid)->unique('id')->values();
    }

    private function assertSiteBelongsToTenant(Tenant $tenant, TenantSite $site): void
    {
        if ((int) $site->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException('Resolved site belongs to another tenant. Refusing to import.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantResolutionPayload(Tenant $tenant, bool $matchedExisting, string $matchedBy): array
    {
        return [
            'matched_existing_tenant' => $matchedExisting,
            'matched_by' => $matchedBy,
            'tenant_display_name' => $tenant->name,
            'tenant_code' => $tenant->external_code,
            'tenant_slug' => $tenant->slug,
            'tenant_uuid' => $tenant->uuid,
            'tenant_status' => $tenant->status instanceof TenantStatus ? $tenant->status->value : (string) $tenant->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function siteResolutionPayload(TenantSite $site, string $matchedBy, bool $matchedExisting): array
    {
        $meta = is_array($site->metadata) ? $site->metadata : [];

        return [
            'matched_existing_site' => $matchedExisting,
            'matched_by' => $matchedBy,
            'site_name' => $site->name,
            'site_code' => $meta['site_code'] ?? null,
            'site_domain' => $site->primary_domain,
            'site_uuid' => $site->uuid,
            'site_status' => $site->status,
        ];
    }

    /**
     * @param  array<string, string|null>  $tenantConfigRow
     */
    private function createLocalTenant(array $tenantConfigRow, ?string $tenantOption, bool $dryRun = false): Tenant
    {
        $name = $this->normalizer->normalizeScalar($tenantConfigRow['tenant_name'] ?? null)
            ?? $this->normalizer->normalizeScalar($tenantOption)
            ?? 'Imported Tenant';

        $slugBase = Str::slug($name) ?: 'imported-tenant';
        $slug = $slugBase;
        $counter = 2;

        while (Tenant::query()->where('slug', $slug)->exists()) {
            $slug = $slugBase.'-'.$counter;
            $counter++;
        }

        $tenant = new Tenant();
        $tenant->uuid = (string) Str::uuid();
        $tenant->name = $name;
        $tenant->slug = $slug;
        $tenant->email = $tenantConfigRow['email'] ?? null;
        $tenant->phone = $tenantConfigRow['whatsapp'] ?? null;
        $tenant->timezone = $tenantConfigRow['timezone'] ?? 'Asia/Kolkata';
        $tenant->locale = $tenantConfigRow['default_locale'] ?? 'en';
        $tenant->status = TenantStatus::Pending->value;

        if (Schema::hasColumn('tenants', 'external_code')) {
            $tenant->external_code = $this->normalizer->normalizeScalar(
                $tenantConfigRow['tenant_code'] ?? $tenantOption,
            );
        }

        if ($dryRun) {
            $tenant->id = 0;

            return $tenant;
        }

        $tenant->status = TenantStatus::Active->value;
        $tenant->activated_at = now();
        $tenant->save();

        return $tenant;
    }
}
