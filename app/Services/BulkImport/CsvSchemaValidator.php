<?php

namespace App\Services\BulkImport;

use RuntimeException;

class CsvSchemaValidator
{
    /**
     * @param  list<array<string, string|null>>  $rows
     */
    public function validate(string $fileName, array $rows): void
    {
        $required = BulkImportSchemas::requiredHeaders($fileName);

        if ($required === null) {
            return;
        }

        if ($rows === []) {
            throw new RuntimeException("CSV {$fileName} contains no data rows.");
        }

        $headers = array_keys(array_diff_key($rows[0], ['__row' => true]));
        $missing = array_values(array_diff($required, $headers));

        if ($missing !== []) {
            throw new RuntimeException(
                "CSV {$fileName} is missing required headers: ".implode(', ', $missing),
            );
        }

        foreach ($rows as $row) {
            $joined = implode('|', array_map(static fn ($value): string => (string) ($value ?? ''), $row));

            if (! mb_check_encoding($joined, 'UTF-8')) {
                throw new RuntimeException(
                    "CSV {$fileName} row {$row['__row']} contains invalid UTF-8.",
                );
            }
        }
    }
}
