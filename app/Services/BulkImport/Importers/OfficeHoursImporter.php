<?php

namespace App\Services\BulkImport\Importers;

use App\Enums\Configuration\DayOfWeek;
use App\Models\TenantOfficeHour;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;

class OfficeHoursImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'office_hours';
    }

    public function fileName(): string
    {
        return 'office_hours.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $day = $this->resolveDay($row['day'] ?? null);

            if ($day === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'Invalid day value.');

                continue;
            }

            if ($context->publicationGuard->blocksPublication($row)) {
                $context->report->recordSkip($this->fileName(), $rowNumber, 'Owner data required; skipping office hour row.', $row['day'] ?? null);

                continue;
            }

            $isClosed = $context->normalizer->parseBool($row['closed'] ?? null) ?? (
                ($row['open_time'] ?? '') === '' && ($row['close_time'] ?? '') === ''
            );

            $existing = TenantOfficeHour::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('day_of_week', $day->value)
                ->first();

            $attributes = [
                'opens_at' => $isClosed ? null : ($row['open_time'] ?? null),
                'closes_at' => $isClosed ? null : ($row['close_time'] ?? null),
                'is_closed' => $isClosed,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'tenant_office_hour', $day->label());

                if ($this->shouldWrite($context)) {
                    $existing->fill($attributes);
                    $existing->save();
                }

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'tenant_office_hour', $day->label());

            if (! $this->shouldWrite($context)) {
                continue;
            }

            TenantOfficeHour::query()->create([
                'tenant_id' => $context->tenant->id,
                'day_of_week' => $day->value,
                ...$attributes,
            ]);
        }
    }

    private function resolveDay(?string $day): ?DayOfWeek
    {
        $day = strtolower(trim((string) $day));

        return match ($day) {
            'monday', 'mon' => DayOfWeek::Monday,
            'tuesday', 'tue' => DayOfWeek::Tuesday,
            'wednesday', 'wed' => DayOfWeek::Wednesday,
            'thursday', 'thu' => DayOfWeek::Thursday,
            'friday', 'fri' => DayOfWeek::Friday,
            'saturday', 'sat' => DayOfWeek::Saturday,
            'sunday', 'sun' => DayOfWeek::Sunday,
            default => null,
        };
    }
}
