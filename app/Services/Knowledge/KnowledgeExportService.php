<?php

namespace App\Services\Knowledge;

use App\Enums\Audit\AuditAction;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Authorised tenant knowledge export to private temporary storage.
 */
class KnowledgeExportService
{
    public function __construct(
        private readonly KnowledgeDiagnosticsService $diagnostics,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @return array{disk: string, path: string, filename: string, mime: string}
     */
    public function export(Tenant $tenant, string $format, ?int $tenantSiteId, User $actor): array
    {
        $format = strtolower($format);
        if (! in_array($format, ['csv', 'json', 'zip'], true)) {
            throw new \InvalidArgumentException('Unsupported export format.');
        }

        if ($tenantSiteId !== null && ! $tenant->sites()->where('id', $tenantSiteId)->exists()) {
            throw new \InvalidArgumentException('Site does not belong to this tenant.');
        }

        $datasets = $this->diagnostics->exportDatasets($tenant, $tenantSiteId);
        $slug = $this->safeSlug((string) ($tenant->slug ?? $tenant->uuid));
        $sitePart = $tenantSiteId !== null ? '-site'.$tenantSiteId : '';
        $date = now()->format('Ymd-His');
        $base = "knowledge-export-{$slug}{$sitePart}-{$date}";

        $disk = 'local';
        $dir = 'private/knowledge-exports/'.$tenant->uuid;
        Storage::disk($disk)->makeDirectory($dir);

        $result = match ($format) {
            'json' => $this->writeJson($disk, $dir, $base, $datasets, $tenant, $tenantSiteId),
            'csv' => $this->writeCsvBundle($disk, $dir, $base, $datasets),
            'zip' => $this->writeZip($disk, $dir, $base, $datasets, $tenant, $tenantSiteId),
        };

        $this->auditLogger->log(AuditAction::KnowledgeExported, null, $tenant->id, [
            'format' => $format,
            'tenant_site_id' => $tenantSiteId,
            'filename' => $result['filename'],
            'changed_fields' => ['export'],
        ], $actor);

        $this->expireOldExports($disk, $dir);

        return $result;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $datasets
     * @return array{disk: string, path: string, filename: string, mime: string}
     */
    private function writeJson(string $disk, string $dir, string $base, array $datasets, Tenant $tenant, ?int $siteId): array
    {
        $filename = $base.'.json';
        $path = $dir.'/'.$filename;
        $payload = [
            'generated_at' => now()->toIso8601String(),
            'tenant_uuid' => $tenant->uuid,
            'tenant_site_id' => $siteId,
            'datasets' => $datasets,
        ];
        Storage::disk($disk)->put($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return ['disk' => $disk, 'path' => $path, 'filename' => $filename, 'mime' => 'application/json'];
    }

    /**
     * Single CSV of knowledge records (format=csv).
     *
     * @param  array<string, list<array<string, mixed>>>  $datasets
     * @return array{disk: string, path: string, filename: string, mime: string}
     */
    private function writeCsvBundle(string $disk, string $dir, string $base, array $datasets): array
    {
        $filename = $base.'-knowledge-records.csv';
        $path = $dir.'/'.$filename;
        $absolute = Storage::disk($disk)->path($path);
        $this->streamCsv($absolute, $datasets['knowledge_records'] ?? []);

        return ['disk' => $disk, 'path' => $path, 'filename' => $filename, 'mime' => 'text/csv'];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $datasets
     * @return array{disk: string, path: string, filename: string, mime: string}
     */
    private function writeZip(string $disk, string $dir, string $base, array $datasets, Tenant $tenant, ?int $siteId): array
    {
        $filename = $base.'.zip';
        $path = $dir.'/'.$filename;
        $absolute = Storage::disk($disk)->path($path);

        $tmpDir = Storage::disk($disk)->path($dir.'/tmp-'.$base);
        if (! is_dir($tmpDir)) {
            mkdir($tmpDir, 0775, true);
        }

        $files = [
            'knowledge-records.csv' => $datasets['knowledge_records'] ?? [],
            'knowledge-aliases.csv' => $datasets['knowledge_aliases'] ?? [],
            'knowledge-sources.csv' => $datasets['knowledge_sources'] ?? [],
            'knowledge-quality-issues.csv' => $datasets['knowledge_quality_issues'] ?? [],
            'unanswered-questions.csv' => $datasets['unanswered_questions'] ?? [],
            'fallback-summary.csv' => $datasets['fallback_summary'] ?? [],
        ];

        foreach ($files as $name => $rows) {
            $this->streamCsv($tmpDir.DIRECTORY_SEPARATOR.$name, $rows);
        }

        file_put_contents(
            $tmpDir.DIRECTORY_SEPARATOR.'export-summary.json',
            json_encode([
                'generated_at' => now()->toIso8601String(),
                'tenant_uuid' => $tenant->uuid,
                'tenant_site_id' => $siteId,
                'counts' => array_map(static fn (array $rows): int => count($rows), $datasets),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );

        $zip = new ZipArchive;
        if ($zip->open($absolute, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Unable to create export ZIP.');
        }
        foreach (array_keys($files) as $name) {
            $zip->addFile($tmpDir.DIRECTORY_SEPARATOR.$name, $name);
        }
        $zip->addFile($tmpDir.DIRECTORY_SEPARATOR.'export-summary.json', 'export-summary.json');
        $zip->close();

        foreach (glob($tmpDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tmpDir);

        return ['disk' => $disk, 'path' => $path, 'filename' => $filename, 'mime' => 'application/zip'];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function streamCsv(string $absolutePath, array $rows): void
    {
        $handle = fopen($absolutePath, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Unable to open export CSV for writing.');
        }

        if ($rows === []) {
            fputcsv($handle, ['empty']);
            fclose($handle);

            return;
        }

        $headers = array_keys($rows[0]);
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            $line = [];
            foreach ($headers as $header) {
                $value = $row[$header] ?? '';
                if (is_array($value)) {
                    $value = json_encode($value);
                }
                $line[] = $value;
            }
            fputcsv($handle, $line);
        }
        fclose($handle);
    }

    private function safeSlug(string $value): string
    {
        $slug = Str::slug($value);
        if ($slug === '') {
            $slug = 'tenant';
        }

        return preg_replace('/[^a-z0-9\-]+/', '', $slug) ?: 'tenant';
    }

    private function expireOldExports(string $disk, string $dir): void
    {
        foreach (Storage::disk($disk)->files($dir) as $file) {
            $modified = Storage::disk($disk)->lastModified($file);
            if ($modified !== false && $modified < now()->subDay()->getTimestamp()) {
                Storage::disk($disk)->delete($file);
            }
        }
    }
}
