<?php

namespace App\Services\BulkImport\Importers;

use App\Models\Location;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class LocationImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'locations';
    }

    public function fileName(): string
    {
        return 'locations.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $code = $context->normalizer->normalizeScalar($row['location_code'] ?? null);

            if ($code === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'location_code is required.');

                continue;
            }

            $existing = $this->findByCode($context, $code);
            $name = trim(($row['city'] ?? '').', '.($row['state'] ?? ''), ', ') ?: $code;
            $status = $context->publicationGuard->resolveCatalogueStatus($row, $row['service_status'] ?? null);
            $attributes = [
                'name' => $name,
                'city' => $row['city'] ?? null,
                'state' => $row['state'] ?? null,
                'status' => $status->value,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'location', $code);

                if ($this->shouldWrite($context)) {
                    $existing->fill($attributes);

                    if (Schema::hasColumn('locations', 'location_code')) {
                        $existing->location_code = $code;
                    }

                    $existing->save();
                }

                $context->locationsByCode[$code] = $existing;

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'location', $code);

            if (! $this->shouldWrite($context)) {
                $virtual = new Location([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $context->tenant->id,
                    'slug' => Location::generateUniqueSlug($name, $context->tenant->id),
                    ...$attributes,
                ]);

                if (Schema::hasColumn('locations', 'location_code')) {
                    $virtual->location_code = $code;
                }

                $context->locationsByCode[$code] = $virtual;

                continue;
            }

            $location = new Location([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $context->tenant->id,
                'slug' => Location::generateUniqueSlug($name, $context->tenant->id),
                ...$attributes,
            ]);

            if (Schema::hasColumn('locations', 'location_code')) {
                $location->location_code = $code;
            }

            $location->save();
            $context->locationsByCode[$code] = $location;
        }
    }

    private function findByCode(ImportContext $context, string $code): ?Location
    {
        if (Schema::hasColumn('locations', 'location_code')) {
            $match = Location::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('location_code', $code)
                ->first();

            if ($match !== null) {
                return $match;
            }
        }

        return Location::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('slug', Str::slug($code))
            ->first();
    }
}
