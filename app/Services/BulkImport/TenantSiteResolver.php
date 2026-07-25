<?php

namespace App\Services\BulkImport;

use App\Enums\Tenancy\TenantStatus;
use App\Models\Tenant;
use App\Models\TenantSettings;
use App\Models\TenantSite;
use Illuminate\Support\Collection;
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

        $resolved = $this->resolveExistingSiteCandidate($tenant, $siteOption, $this->domainFromSiteRows($siteOption, $siteRows));

        if ($resolved['conflict']) {
            throw new RuntimeException('Ambiguous site match for "'.$siteOption.'" within tenant. Refusing to import.');
        }

        if ($resolved['site'] !== null) {
            $this->assertSiteBelongsToTenant($tenant, $resolved['site']);

            return [
                'site' => $resolved['site'],
                'resolution' => $this->siteResolutionPayload(
                    $resolved['site'],
                    $siteOption,
                    true,
                    $resolved['matched_by'],
                    $resolved['normalized_domain'],
                    $resolved['site_code_backfill_proposed'],
                ),
            ];
        }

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

        $resolved = $this->resolveExistingSiteCandidate(
            $tenant,
            $siteOption,
            $this->domainFromSiteRows($siteOption, $siteRows),
        );

        if ($resolved['conflict']) {
            throw new RuntimeException('Ambiguous site match for "'.$siteOption.'" within tenant. Refusing to import.');
        }

        if ($resolved['site'] !== null) {
            $this->assertSiteBelongsToTenant($tenant, $resolved['site']);
        }

        return $resolved['site'];
    }

    /**
     * Resolve an existing same-tenant site by site_code, then unique normalized domain.
     *
     * @return array{
     *     site: ?TenantSite,
     *     matched_by: ?string,
     *     conflict: bool,
     *     site_code_backfill_proposed: bool,
     *     normalized_domain: ?string
     * }
     */
    public function resolveExistingSiteCandidate(Tenant $tenant, string $siteCode, ?string $domain = null): array
    {
        $siteCode = trim($siteCode);
        $normalizedDomain = $this->normalizer->normalizeDomain($domain);

        $byCode = $this->findSiteMatchesByCode($tenant, $siteCode);
        if ($byCode->count() === 1) {
            $site = $byCode->first();

            return [
                'site' => $site,
                'matched_by' => 'site_code',
                'conflict' => false,
                'site_code_backfill_proposed' => false,
                'normalized_domain' => $this->normalizer->normalizeDomain($site->primary_domain) ?? $normalizedDomain,
            ];
        }

        if ($byCode->count() > 1) {
            return [
                'site' => null,
                'matched_by' => null,
                'conflict' => true,
                'site_code_backfill_proposed' => false,
                'normalized_domain' => $normalizedDomain,
            ];
        }

        if ($normalizedDomain === null) {
            return [
                'site' => null,
                'matched_by' => null,
                'conflict' => false,
                'site_code_backfill_proposed' => false,
                'normalized_domain' => null,
            ];
        }

        $byDomain = $this->findSitesByNormalizedDomain($tenant, $normalizedDomain);
        if ($byDomain->count() > 1) {
            return [
                'site' => null,
                'matched_by' => null,
                'conflict' => true,
                'site_code_backfill_proposed' => false,
                'normalized_domain' => $normalizedDomain,
            ];
        }

        if ($byDomain->count() === 1) {
            $site = $byDomain->first();
            $metaCode = is_array($site->metadata) ? ($site->metadata['site_code'] ?? null) : null;
            $blankCode = $metaCode === null || trim((string) $metaCode) === '';

            return [
                'site' => $site,
                'matched_by' => 'normalized_domain',
                'conflict' => false,
                'site_code_backfill_proposed' => $blankCode && $siteCode !== '',
                'normalized_domain' => $normalizedDomain,
            ];
        }

        return [
            'site' => null,
            'matched_by' => null,
            'conflict' => false,
            'site_code_backfill_proposed' => false,
            'normalized_domain' => $normalizedDomain,
        ];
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
        $matches = $this->findSiteMatchesByCode($tenant, (string) $siteCode);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * Safely backfill metadata.site_code when blank. Preserves existing ID.
     */
    public function backfillSiteCodeIfBlank(TenantSite $site, string $siteCode, bool $dryRun): bool
    {
        $meta = is_array($site->metadata) ? $site->metadata : [];
        $existingCode = $meta['site_code'] ?? null;

        if ($existingCode !== null && trim((string) $existingCode) !== '') {
            return false;
        }

        $meta['site_code'] = $siteCode;

        if (! $dryRun && $site->exists) {
            $site->metadata = $meta;
            $site->save();
        } else {
            $site->metadata = $meta;
        }

        return true;
    }

    /**
     * @return Collection<int, Tenant>
     */
    private function findTenantMatches(string $identifier): Collection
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
     * Exact site_code / name / uuid matches within tenant only.
     *
     * @return Collection<int, TenantSite>
     */
    private function findSiteMatchesByCode(Tenant $tenant, string $siteCode): Collection
    {
        $siteCode = trim($siteCode);
        if ($siteCode === '') {
            return collect();
        }

        $query = TenantSite::query()->where('tenant_id', $tenant->id);

        $byMeta = (clone $query)->where('metadata->site_code', $siteCode)->get();
        $byName = (clone $query)->where('name', $siteCode)->get();
        $byUuid = Str::isUuid($siteCode)
            ? (clone $query)->where('uuid', $siteCode)->get()
            : collect();

        return $byMeta->merge($byName)->merge($byUuid)->unique('id')->values();
    }

    /**
     * @return Collection<int, TenantSite>
     */
    public function findSitesByNormalizedDomain(Tenant $tenant, string $normalizedDomain): Collection
    {
        $sites = TenantSite::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('primary_domain')
            ->get();

        return $sites->filter(function (TenantSite $site) use ($normalizedDomain): bool {
            $existing = $this->normalizer->normalizeDomain($site->primary_domain);

            return $existing !== null && $existing === $normalizedDomain;
        })->values();
    }

    /**
     * @param  list<array<string, string|null>>  $siteRows
     */
    private function domainFromSiteRows(string $siteOption, array $siteRows): ?string
    {
        foreach ($siteRows as $row) {
            $code = $this->normalizer->normalizeScalar($row['site_code'] ?? null);
            if ($code !== null && strcasecmp($code, $siteOption) === 0) {
                return $this->normalizer->normalizeScalar($row['domain'] ?? null)
                    ?? $this->normalizer->normalizeScalar($row['base_url'] ?? null);
            }
        }

        return null;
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
            'matched_existing' => $matchedExisting ? 'yes' : 'no',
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
    public function siteResolutionPayload(
        TenantSite $site,
        string $requestedSiteCode,
        bool $matchedExisting,
        ?string $matchedByMethod = null,
        ?string $normalizedDomain = null,
        bool $siteCodeBackfillProposed = false,
    ): array {
        $meta = is_array($site->metadata) ? $site->metadata : [];
        $normalizedExisting = $this->normalizer->normalizeDomain($site->primary_domain) ?? $normalizedDomain;

        return [
            'matched_existing_site' => $matchedExisting,
            'matched_existing' => $matchedExisting ? 'yes' : 'no',
            'created_from_bundle' => ! $matchedExisting,
            'matched_by' => $matchedByMethod ?? $requestedSiteCode,
            'site_name' => $site->name,
            'site_display_name' => $site->name,
            'site_code' => $meta['site_code'] ?? ($siteCodeBackfillProposed ? $requestedSiteCode : null),
            'site_domain' => $site->primary_domain,
            'normalized_existing_domain' => $normalizedExisting,
            'site_uuid' => $site->uuid,
            'site_status' => $site->status,
            'site_code_backfill_proposed' => $siteCodeBackfillProposed,
            'requested_site_code' => $requestedSiteCode,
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
