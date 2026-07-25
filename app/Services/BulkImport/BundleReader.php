<?php

namespace App\Services\BulkImport;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class BundleReader
{
    /**
     * @return array{extract_path: string, files: list<string>}
     */
    public function open(string $bundlePath): array
    {
        if (! is_file($bundlePath)) {
            throw new RuntimeException("Bundle not found: {$bundlePath}");
        }

        $zip = new ZipArchive();
        $opened = $zip->open($bundlePath);

        if ($opened !== true) {
            throw new RuntimeException("Unable to open ZIP bundle: {$bundlePath}");
        }

        $extractPath = storage_path('app/bulk-imports/tmp/'.Str::uuid()->toString());
        File::ensureDirectoryExists($extractPath);

        if (! $zip->extractTo($extractPath)) {
            $zip->close();
            throw new RuntimeException('Failed to extract ZIP bundle.');
        }

        $zip->close();

        $files = collect(File::files($extractPath))
            ->map(static fn (\SplFileInfo $file): string => $file->getFilename())
            ->sort()
            ->values()
            ->all();

        return [
            'extract_path' => $extractPath,
            'files' => $files,
        ];
    }

    /**
     * @return list<array<string, string|null>>
     */
    public function readCsv(string $extractPath, string $fileName): array
    {
        $path = $extractPath.DIRECTORY_SEPARATOR.$fileName;

        if (! is_file($path)) {
            throw new RuntimeException("CSV file missing from bundle: {$fileName}");
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Unable to read CSV file: {$fileName}");
        }

        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $headers = fgetcsv($handle);

        if ($headers === false || $headers === [null]) {
            fclose($handle);

            return [];
        }

        $headers = array_map(static fn ($header): string => trim((string) $header), $headers);
        $rows = [];
        $rowNumber = 1;

        while (($data = fgetcsv($handle)) !== false) {
            $rowNumber++;

            if ($this->isBlankRow($data)) {
                continue;
            }

            $assoc = ['__row' => (string) $rowNumber];

            foreach ($headers as $index => $header) {
                $assoc[$header] = isset($data[$index]) ? (string) $data[$index] : null;
            }

            $rows[] = $assoc;
        }

        fclose($handle);

        return $rows;
    }

    public function cleanup(string $extractPath): void
    {
        if (is_dir($extractPath)) {
            File::deleteDirectory($extractPath);
        }
    }

    /**
     * @param  list<string|null>  $row
     */
    private function isBlankRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }
}
