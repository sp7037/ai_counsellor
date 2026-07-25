<?php

namespace App\Services\BulkImport;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ImportReport
{
    public int $inserted = 0;

    public int $updated = 0;

    public int $skipped = 0;

    public int $errors = 0;

    public int $blockedPublish = 0;

    public int $conflicts = 0;

    /** @var list<array<string, mixed>> */
    private array $entries = [];

    /** @var array<string, mixed> */
    private array $resolution = [];

    public function __construct(
        private readonly bool $dryRun,
        private readonly string $bundlePath,
        private readonly ?string $tenantIdentifier,
    ) {}

    /**
     * @param  array<string, mixed>  $resolution
     */
    public function setResolution(array $resolution): void
    {
        $this->resolution = $resolution;
    }

    public function recordInsert(string $file, int $row, string $entity, ?string $key = null): void
    {
        $this->inserted++;
        $this->entries[] = [
            'action' => 'insert',
            'file' => $file,
            'row' => $row,
            'entity' => $entity,
            'key' => $key,
        ];
    }

    public function recordUpdate(string $file, int $row, string $entity, ?string $key = null): void
    {
        $this->updated++;
        $this->entries[] = [
            'action' => 'update',
            'file' => $file,
            'row' => $row,
            'entity' => $entity,
            'key' => $key,
        ];
    }

    public function recordSkip(string $file, int $row, string $reason, ?string $key = null): void
    {
        $this->skipped++;
        $this->entries[] = [
            'action' => 'skip',
            'file' => $file,
            'row' => $row,
            'reason' => $reason,
            'key' => $key,
        ];
    }

    public function recordError(string $file, int $row, string $message, ?string $key = null): void
    {
        $this->errors++;
        $this->entries[] = [
            'action' => 'error',
            'file' => $file,
            'row' => $row,
            'message' => $message,
            'key' => $key,
        ];
    }

    public function recordBlockedPublish(string $file, int $row, string $reason, ?string $key = null): void
    {
        $this->blockedPublish++;
        $this->entries[] = [
            'action' => 'blocked_publish',
            'file' => $file,
            'row' => $row,
            'reason' => $reason,
            'key' => $key,
        ];
    }

    public function recordConflict(string $file, int $row, string $message, ?string $key = null): void
    {
        $this->conflicts++;
        $this->errors++;
        $this->entries[] = [
            'action' => 'conflict',
            'file' => $file,
            'row' => $row,
            'message' => $message,
            'key' => $key,
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function recordLegacyWarning(string $file, string $reason, array $details = []): void
    {
        $this->entries[] = [
            'action' => 'legacy_warning',
            'file' => $file,
            'row' => 0,
            'reason' => $reason,
            'details' => $details,
        ];
    }

    /**
     * @return array{json: string, csv: string, summary: array<string, mixed>}
     */
    public function write(): array
    {
        $directory = storage_path('app/bulk-imports/'.now()->format('Y-m-d_His').'_'.Str::uuid()->toString());
        File::ensureDirectoryExists($directory);

        $summary = [
            'dry_run' => $this->dryRun,
            'bundle_path' => $this->bundlePath,
            'tenant_identifier' => $this->tenantIdentifier,
            'inserted' => $this->inserted,
            'updated' => $this->updated,
            'skipped' => $this->skipped,
            'errors' => $this->errors,
            'conflicts' => $this->conflicts,
            'blocked_publish' => $this->blockedPublish,
            'resolution' => $this->resolution,
            'generated_at' => now()->toIso8601String(),
            'entries' => $this->entries,
        ];

        $jsonPath = $directory.'/report.json';
        $csvPath = $directory.'/report.csv';

        file_put_contents($jsonPath, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $handle = fopen($csvPath, 'wb');
        fputcsv($handle, ['action', 'file', 'row', 'entity', 'key', 'reason', 'message']);

        foreach ($this->entries as $entry) {
            fputcsv($handle, [
                $entry['action'] ?? '',
                $entry['file'] ?? '',
                $entry['row'] ?? '',
                $entry['entity'] ?? '',
                $entry['key'] ?? '',
                $entry['reason'] ?? '',
                $entry['message'] ?? '',
            ]);
        }

        fclose($handle);

        return [
            'json' => $jsonPath,
            'csv' => $csvPath,
            'summary' => $summary,
        ];
    }
}
