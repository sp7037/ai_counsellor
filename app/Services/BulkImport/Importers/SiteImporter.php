<?php

namespace App\Services\BulkImport\Importers;

use App\Enums\Tenancy\TenantSiteStatus;
use App\Enums\Tenancy\TenantSiteType;
use App\Models\TenantSite;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Str;

class SiteImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'sites';
    }

    public function fileName(): string
    {
        return 'sites.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $siteCode = $context->normalizer->normalizeScalar($row['site_code'] ?? null);

            if ($siteCode === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'site_code is required.', $siteCode);

                continue;
            }

            $domain = $context->normalizer->normalizeScalar($row['domain'] ?? null)
                ?? $context->normalizer->normalizeScalar($row['base_url'] ?? null);

            $resolved = $context->siteResolver->resolveExistingSiteCandidate(
                $context->tenant,
                $siteCode,
                $domain,
            );

            if ($resolved['conflict']) {
                $context->report->recordConflict(
                    $this->fileName(),
                    $rowNumber,
                    'Ambiguous same-tenant site match for '.$siteCode.'; no write.',
                    $siteCode,
                );

                continue;
            }

            $existing = $resolved['site'];
            $metadata = array_filter([
                'site_code' => $siteCode,
                'base_url' => $row['base_url'] ?? null,
                'tenant_code' => $row['tenant_code'] ?? null,
            ]);
            $isDefault = in_array(strtolower((string) ($row['default_site'] ?? '')), ['yes', 'true', '1', 'y'], true);
            $status = strtolower((string) ($row['status'] ?? 'active')) === 'active'
                ? TenantSiteStatus::Active
                : TenantSiteStatus::PendingVerification;

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'tenant_site', $siteCode);

                if ($this->shouldWrite($context)) {
                    $existing->name = $row['site_name'] ?? $existing->name;
                    if ($domain !== null && ($existing->primary_domain === null || trim((string) $existing->primary_domain) === '')) {
                        $existing->primary_domain = $domain;
                    }
                    $existing->status = $status;
                    $existing->is_default = $isDefault || $existing->is_default;
                    $mergedMeta = array_merge($existing->metadata ?? [], $metadata);
                    // Preserve non-blank existing site_code; only backfill when blank.
                    $existingCode = is_array($existing->metadata) ? ($existing->metadata['site_code'] ?? null) : null;
                    if ($existingCode !== null && trim((string) $existingCode) !== '') {
                        $mergedMeta['site_code'] = $existingCode;
                    }
                    $existing->metadata = $mergedMeta;
                    $existing->save();
                } elseif ($resolved['site_code_backfill_proposed']) {
                    $context->siteResolver->backfillSiteCodeIfBlank($existing, $siteCode, true);
                }

                $context->sitesByCode[$siteCode] = $existing;

                if ($isDefault || $context->site === null || ! $context->site->exists) {
                    $context->site = $existing;
                }

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'tenant_site', $siteCode);

            if (! $this->shouldWrite($context)) {
                $virtual = new TenantSite([
                    'tenant_id' => $context->tenant->id,
                    'name' => $row['site_name'] ?? $siteCode,
                    'primary_domain' => $domain,
                    'metadata' => $metadata,
                    'is_default' => $isDefault,
                ]);
                $context->sitesByCode[$siteCode] = $virtual;

                if ($isDefault) {
                    $context->site = $virtual;
                }

                continue;
            }

            $site = TenantSite::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $context->tenant->id,
                'name' => $row['site_name'] ?? $siteCode,
                'type' => TenantSiteType::Website->value,
                'primary_domain' => $domain,
                'status' => $status->value,
                'metadata' => $metadata,
                'is_default' => $isDefault,
            ]);

            $context->sitesByCode[$siteCode] = $site;

            if ($isDefault) {
                $context->site = $site;
            }
        }
    }
}
