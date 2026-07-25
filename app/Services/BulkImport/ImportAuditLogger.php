<?php

namespace App\Services\BulkImport;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ImportAuditLogger
{
    /**
     * @param  array<string, mixed>  $summary
     */
    public function logBatch(
        int $tenantId,
        ?int $tenantSiteId,
        string $bundlePath,
        ?string $tenantIdentifier,
        bool $committed,
        array $summary,
        ?string $jsonPath,
        ?string $csvPath,
    ): ?int {
        if (! Schema::hasTable('tenant_bulk_import_batches')) {
            Log::channel('single')->info('tenant_bulk_import', [
                'tenant_id' => $tenantId,
                'tenant_site_id' => $tenantSiteId,
                'bundle_path' => $bundlePath,
                'tenant_identifier' => $tenantIdentifier,
                'committed' => $committed,
                'summary' => $summary,
                'report_json_path' => $jsonPath,
                'report_csv_path' => $csvPath,
            ]);

            return null;
        }

        return (int) \Illuminate\Support\Facades\DB::table('tenant_bulk_import_batches')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'tenant_site_id' => $tenantSiteId,
            'bundle_path' => $bundlePath,
            'tenant_identifier' => $tenantIdentifier,
            'committed' => $committed,
            'inserted' => (int) ($summary['inserted'] ?? 0),
            'updated' => (int) ($summary['updated'] ?? 0),
            'skipped' => (int) ($summary['skipped'] ?? 0),
            'errors' => (int) ($summary['errors'] ?? 0),
            'blocked_publish' => (int) ($summary['blocked_publish'] ?? 0),
            'report_json_path' => $jsonPath,
            'report_csv_path' => $csvPath,
            'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            'started_at' => now(),
            'finished_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
