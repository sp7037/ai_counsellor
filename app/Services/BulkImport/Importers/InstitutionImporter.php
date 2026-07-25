<?php

namespace App\Services\BulkImport\Importers;

use App\Models\Institution;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class InstitutionImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'institutions';
    }

    public function fileName(): string
    {
        return 'institutions.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $code = $context->normalizer->normalizeScalar($row['institution_code'] ?? null);

            if ($code === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'institution_code is required.');

                continue;
            }

            $existing = $this->findByCode($context, $code);
            $status = $context->publicationGuard->resolveCatalogueStatus($row);
            $attributes = [
                'name' => $row['institution_name'] ?? $code,
                'description' => $row['description'] ?? null,
                'city' => $row['city'] ?? null,
                'state' => $row['state'] ?? null,
                'country' => $row['country'] ?? null,
                'status' => $status->value,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'institution', $code);

                if ($this->shouldWrite($context)) {
                    $existing->fill($attributes);

                    if (Schema::hasColumn('institutions', 'institution_code')) {
                        $existing->institution_code = $code;
                    }

                    $existing->save();
                }

                $context->institutionsByCode[$code] = $existing;

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'institution', $code);

            if (! $this->shouldWrite($context)) {
                $virtual = new Institution([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $context->tenant->id,
                    'slug' => Institution::generateUniqueSlug($attributes['name'], $context->tenant->id),
                    ...$attributes,
                ]);

                if (Schema::hasColumn('institutions', 'institution_code')) {
                    $virtual->institution_code = $code;
                }

                $context->institutionsByCode[$code] = $virtual;

                continue;
            }

            $institution = new Institution([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $context->tenant->id,
                'slug' => Institution::generateUniqueSlug($attributes['name'], $context->tenant->id),
                ...$attributes,
            ]);

            if (Schema::hasColumn('institutions', 'institution_code')) {
                $institution->institution_code = $code;
            }

            $institution->save();
            $context->institutionsByCode[$code] = $institution;
        }
    }

    private function findByCode(ImportContext $context, string $code): ?Institution
    {
        if (Schema::hasColumn('institutions', 'institution_code')) {
            $match = Institution::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('institution_code', $code)
                ->first();

            if ($match !== null) {
                return $match;
            }
        }

        return Institution::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('slug', Str::slug($code))
            ->first();
    }
}
