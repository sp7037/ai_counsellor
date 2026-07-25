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
     */
    public function resolveTenant(
        ?string $tenantOption,
        array $tenantConfigRow,
        bool $ensureTenant,
        bool $dryRun = false,
    ): Tenant {
        $candidates = array_values(array_filter([
            $tenantOption,
            $tenantConfigRow['tenant_code'] ?? null,
            $tenantConfigRow['tenant_name'] ?? null,
        ]));

        foreach ($candidates as $candidate) {
            $tenant = $this->findTenant($candidate);

            if ($tenant !== null) {
                return $tenant;
            }
        }

        if ($ensureTenant && app()->environment('local')) {
            return $this->createLocalTenant($tenantConfigRow, $tenantOption, $dryRun);
        }

        throw new RuntimeException(
            'Unable to match tenant. Provide --tenant or include tenant_config.csv, or use --ensure-tenant in local.',
        );
    }

    /**
     * @param  list<array<string, string|null>>  $siteRows
     */
    public function resolveSite(Tenant $tenant, ?string $siteOption, array $siteRows): TenantSite
    {
        if ($siteOption !== null && $siteOption !== '') {
            $site = $this->findSiteByCode($tenant, $siteOption);

            if ($site !== null) {
                return $site;
            }
        }

        foreach ($siteRows as $row) {
            if ($this->isDefaultSiteRow($row)) {
                $site = $this->findSiteByCode($tenant, $row['site_code'] ?? null);

                if ($site !== null) {
                    return $site;
                }
            }
        }

        if ($siteRows !== []) {
            $firstCode = $this->normalizer->normalizeScalar($siteRows[0]['site_code'] ?? null);

            if ($firstCode !== null) {
                $site = $this->findSiteByCode($tenant, $firstCode);

                if ($site !== null) {
                    return $site;
                }
            }
        }

        $default = TenantSite::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_default', true)
            ->first();

        if ($default !== null) {
            return $default;
        }

        $any = TenantSite::query()->where('tenant_id', $tenant->id)->first();

        if ($any !== null) {
            return $any;
        }

        throw new RuntimeException('No tenant site available. Import sites.csv first or provide --site.');
    }

    /**
     * @param  array<string, string|null>  $tenantConfigRow
     */
    public function applyTenantConfig(Tenant $tenant, array $tenantConfigRow, bool $dryRun): void
    {
        if ($tenantConfigRow === []) {
            return;
        }

        $updates = [];

        if (Schema::hasColumn('tenants', 'external_code')) {
            $externalCode = $this->normalizer->normalizeScalar($tenantConfigRow['tenant_code'] ?? null);

            if ($externalCode !== null && $tenant->external_code !== $externalCode) {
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

        $settingsData = [
            'display_name' => $tenantConfigRow['tenant_name'] ?? null,
            'metadata' => array_filter([
                'website' => $tenantConfigRow['website'] ?? null,
                'whatsapp' => $tenantConfigRow['whatsapp'] ?? null,
                'default_currency' => $tenantConfigRow['default_currency'] ?? null,
            ]),
        ];

        if ($dryRun) {
            return;
        }

        $settings = TenantSettings::query()->where('tenant_id', $tenant->id)->first();

        if ($settings === null) {
            $settings = new TenantSettings();
            $settings->tenant_id = $tenant->id;
        }

        $metadata = array_merge($settings->metadata ?? [], $settingsData['metadata']);
        $settings->fill(array_filter([
            'display_name' => $settingsData['display_name'],
            'default_locale' => $tenantConfigRow['default_locale'] ?? $settings->default_locale,
        ]));
        $settings->metadata = $metadata;
        $settings->save();
    }

    public function findSiteByCode(Tenant $tenant, ?string $siteCode): ?TenantSite
    {
        $siteCode = $this->normalizer->normalizeScalar($siteCode);

        if ($siteCode === null) {
            return null;
        }

        return TenantSite::query()
            ->where('tenant_id', $tenant->id)
            ->where(function ($query) use ($siteCode): void {
                $query->where('metadata->site_code', $siteCode);

                if (Schema::hasColumn('tenant_sites', 'metadata')) {
                    return;
                }
            })
            ->first();
    }

    private function findTenant(string $identifier): ?Tenant
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return null;
        }

        $query = Tenant::query();

        if (Schema::hasColumn('tenants', 'external_code')) {
            $match = (clone $query)->where('external_code', $identifier)->first();

            if ($match !== null) {
                return $match;
            }
        }

        if (Str::isUuid($identifier)) {
            return (clone $query)->where('uuid', $identifier)->first();
        }

        return (clone $query)
            ->where('slug', $identifier)
            ->orWhere('name', $identifier)
            ->first();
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

        // Dry-run must not persist; use a synthetic id so FK maps remain in-memory only.
        if ($dryRun) {
            $tenant->id = 0;

            return $tenant;
        }

        $tenant->status = TenantStatus::Active->value;
        $tenant->activated_at = now();
        $tenant->save();

        return $tenant;
    }

    /**
     * @param  array<string, string|null>  $row
     */
    private function isDefaultSiteRow(array $row): bool
    {
        $value = strtolower((string) ($row['default_site'] ?? ''));

        return in_array($value, ['yes', 'true', '1', 'y'], true);
    }
}
