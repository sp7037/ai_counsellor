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

            $existing = $context->siteResolver->findSiteByCode($context->tenant, $siteCode);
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
                    $existing->primary_domain = $row['domain'] ?? $existing->primary_domain;
                    $existing->status = $status;
                    $existing->is_default = $isDefault || $existing->is_default;
                    $existing->metadata = array_merge($existing->metadata ?? [], $metadata);
                    $existing->save();
                }

                $context->sitesByCode[$siteCode] = $existing;

                if ($isDefault) {
                    $context->site = $existing;
                }

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'tenant_site', $siteCode);

            if (! $this->shouldWrite($context)) {
                $virtual = new TenantSite([
                    'tenant_id' => $context->tenant->id,
                    'name' => $row['site_name'] ?? $siteCode,
                    'primary_domain' => $row['domain'] ?? null,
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
                'primary_domain' => $row['domain'] ?? null,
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
