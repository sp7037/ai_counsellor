<?php

namespace App\Services\BulkImport\Importers;

use App\Models\Service;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ServiceImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'services';
    }

    public function fileName(): string
    {
        return 'services.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $code = $context->normalizer->normalizeScalar($row['service_code'] ?? null);

            if ($code === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'service_code is required.');

                continue;
            }

            $existing = $this->findByCode($context, $code);
            $status = $context->publicationGuard->resolveCatalogueStatus($row);
            $attributes = [
                'name' => $row['service_name'] ?? $code,
                'description' => $row['description'] ?? null,
                'status' => $status->value,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'service', $code);

                if ($this->shouldWrite($context)) {
                    $existing->fill($attributes);

                    if (Schema::hasColumn('services', 'service_code')) {
                        $existing->service_code = $code;
                    }

                    $existing->save();
                }

                $context->servicesByCode[$code] = $existing;

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'service', $code);

            if (! $this->shouldWrite($context)) {
                continue;
            }

            $service = new Service([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $context->tenant->id,
                'slug' => Service::generateUniqueSlug($attributes['name'], $context->tenant->id),
                ...$attributes,
            ]);

            if (Schema::hasColumn('services', 'service_code')) {
                $service->service_code = $code;
            }

            $service->save();
            $context->servicesByCode[$code] = $service;
        }
    }

    private function findByCode(ImportContext $context, string $code): ?Service
    {
        if (Schema::hasColumn('services', 'service_code')) {
            $match = Service::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('service_code', $code)
                ->first();

            if ($match !== null) {
                return $match;
            }
        }

        return Service::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('slug', Str::slug($code))
            ->first();
    }
}
