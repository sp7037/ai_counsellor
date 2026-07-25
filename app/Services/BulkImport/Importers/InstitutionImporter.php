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

            $match = $this->resolveExisting($context, $code, $row, $rowNumber);
            if ($match['conflict']) {
                continue;
            }

            $existing = $match['institution'];
            $status = $context->publicationGuard->resolveCatalogueStatus($row);
            $incoming = [
                'name' => $row['institution_name'] ?? $code,
                'description' => $row['description'] ?? null,
                'city' => $row['city'] ?? null,
                'state' => $row['state'] ?? null,
                'country' => $row['country'] ?? null,
                'status' => $status->value,
            ];

            if ($existing !== null) {
                if ($match['material_conflict']) {
                    $context->report->recordConflict(
                        $this->fileName(),
                        $rowNumber,
                        'Matched institution has materially different verified data; no overwrite.',
                        $code,
                    );

                    continue;
                }

                $context->report->recordUpdate($this->fileName(), $rowNumber, 'institution', $code);

                if ($this->shouldWrite($context)) {
                    $existing->fill($this->compatibleAttributes($existing, $incoming));

                    if (Schema::hasColumn('institutions', 'institution_code')) {
                        $existingCode = $existing->institution_code ?? null;
                        if ($existingCode === null || trim((string) $existingCode) === '') {
                            $existing->institution_code = $code;
                        }
                    }

                    $existing->save();
                } elseif (Schema::hasColumn('institutions', 'institution_code')) {
                    // Dry-run: expose proposed backfill on the in-memory model for downstream resolvers.
                    $existingCode = $existing->institution_code ?? null;
                    if ($existingCode === null || trim((string) $existingCode) === '') {
                        $existing->institution_code = $code;
                    }
                }

                $context->institutionsByCode[$code] = $existing;

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'institution', $code);

            if (! $this->shouldWrite($context)) {
                $virtual = new Institution([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $context->tenant->id,
                    'slug' => Institution::generateUniqueSlug($incoming['name'], $context->tenant->id),
                    ...$incoming,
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
                'slug' => Institution::generateUniqueSlug($incoming['name'], $context->tenant->id),
                ...$incoming,
            ]);

            if (Schema::hasColumn('institutions', 'institution_code')) {
                $institution->institution_code = $code;
            }

            $institution->save();
            $context->institutionsByCode[$code] = $institution;
        }
    }

    /**
     * @param  array<string, string|null>  $row
     * @return array{institution: ?Institution, conflict: bool, material_conflict: bool}
     */
    private function resolveExisting(ImportContext $context, string $code, array $row, int $rowNumber): array
    {
        $byCode = $this->findByCode($context, $code);
        if ($byCode !== null) {
            return [
                'institution' => $byCode,
                'conflict' => false,
                'material_conflict' => $this->hasMaterialConflict($byCode, $row),
            ];
        }

        $name = $context->normalizer->normalizeInstitutionName($row['institution_name'] ?? null);
        $city = $context->normalizer->normalizePlace($row['city'] ?? null);
        $state = $context->normalizer->normalizePlace($row['state'] ?? null);

        if ($name === null || $city === null) {
            return ['institution' => null, 'conflict' => false, 'material_conflict' => false];
        }

        $candidates = Institution::query()
            ->where('tenant_id', $context->tenant->id)
            ->get()
            ->filter(function (Institution $institution) use ($context, $name, $city, $state): bool {
                $existingName = $context->normalizer->normalizeInstitutionName($institution->name);
                $existingCity = $context->normalizer->normalizePlace($institution->city);
                if ($existingName !== $name || $existingCity !== $city) {
                    return false;
                }

                if ($state === null) {
                    return true;
                }

                $existingState = $context->normalizer->normalizePlace($institution->state);

                return $existingState === null || $existingState === $state;
            })
            ->values();

        if ($candidates->count() > 1) {
            $context->report->recordConflict(
                $this->fileName(),
                $rowNumber,
                'Ambiguous institution name/city match; no write.',
                $code,
            );

            return ['institution' => null, 'conflict' => true, 'material_conflict' => false];
        }

        if ($candidates->count() === 1) {
            $match = $candidates->first();

            return [
                'institution' => $match,
                'conflict' => false,
                'material_conflict' => $this->hasMaterialConflict($match, $row),
            ];
        }

        return ['institution' => null, 'conflict' => false, 'material_conflict' => false];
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

    /**
     * @param  array<string, string|null>  $row
     */
    private function hasMaterialConflict(Institution $existing, array $row): bool
    {
        $incomingCity = $this->normalizeForCompare($row['city'] ?? null);
        $existingCity = $this->normalizeForCompare($existing->city);
        if ($incomingCity !== null && $existingCity !== null && $incomingCity !== $existingCity) {
            return true;
        }

        $incomingState = $this->normalizeForCompare($row['state'] ?? null);
        $existingState = $this->normalizeForCompare($existing->state);
        if ($incomingState !== null && $existingState !== null && $incomingState !== $existingState) {
            return true;
        }

        $incomingCountry = $this->normalizeForCompare($row['country'] ?? null);
        $existingCountry = $this->normalizeForCompare($existing->country);
        if ($incomingCountry !== null && $existingCountry !== null && $incomingCountry !== $existingCountry) {
            return true;
        }

        return false;
    }

    /**
     * Fill only missing/compatible fields; never overwrite non-empty verified values with different data.
     *
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function compatibleAttributes(Institution $existing, array $incoming): array
    {
        $out = [];

        foreach (['description', 'city', 'state', 'country'] as $field) {
            $current = $existing->{$field} ?? null;
            $next = $incoming[$field] ?? null;
            if (($current === null || trim((string) $current) === '') && $next !== null && trim((string) $next) !== '') {
                $out[$field] = $next;
            }
        }

        // Preserve existing name when present; fill only if blank.
        if (($existing->name === null || trim((string) $existing->name) === '') && ! empty($incoming['name'])) {
            $out['name'] = $incoming['name'];
        }

        // Status: only fill draft→bundle status when existing is blank/null-ish; otherwise keep existing.
        if ($existing->status === null && isset($incoming['status'])) {
            $out['status'] = $incoming['status'];
        }

        return $out;
    }

    private function normalizeForCompare(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = mb_strtolower(trim((string) $value));

        return $value === '' ? null : $value;
    }
}
