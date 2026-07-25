<?php

namespace App\Services\BulkImport\Importers;

use App\Models\CourseInstitution;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;

class CourseAvailabilityImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'course_availability';
    }

    public function fileName(): string
    {
        return 'course_availability.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $courseCode = $context->normalizer->normalizeCourseCode($row['course_code'] ?? null);
            $institutionCode = $context->normalizer->normalizeScalar($row['institution_code'] ?? null);
            $availabilityCode = $context->normalizer->normalizeScalar($row['availability_code'] ?? null);

            if ($courseCode === null || $institutionCode === null) {
                $context->report->recordSkip(
                    $this->fileName(),
                    $rowNumber,
                    'Missing course_code or institution_code.',
                    $availabilityCode,
                );

                continue;
            }

            $course = $context->courseByCode($courseCode);
            $institution = $context->institutionByCode($institutionCode);

            if ($course === null || $institution === null) {
                $context->report->recordError(
                    $this->fileName(),
                    $rowNumber,
                    'Unable to resolve course or institution foreign keys.',
                    $availabilityCode,
                );

                continue;
            }

            $status = $context->publicationGuard->resolvePublishableStatus($row);

            if ($status->value === 'draft') {
                $context->report->recordBlockedPublish($this->fileName(), $rowNumber, 'Availability kept draft.', $availabilityCode);
            }

            $locationCode = $context->normalizer->normalizeScalar($row['location_code'] ?? null);
            $notes = trim(($row['notes'] ?? '').($locationCode ? " [location={$locationCode}]" : ''));

            $existing = CourseInstitution::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('course_id', $course->id)
                ->where('institution_id', $institution->id)
                ->first();

            $attributes = [
                'intake_label' => $row['availability_status'] ?? null,
                'notes' => $notes !== '' ? $notes : null,
                'status' => $status->value,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'course_institution', $availabilityCode ?? "{$courseCode}/{$institutionCode}");

                if ($this->shouldWrite($context)) {
                    $existing->fill($attributes);
                    $existing->save();
                }

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'course_institution', $availabilityCode ?? "{$courseCode}/{$institutionCode}");

            if (! $this->shouldWrite($context)) {
                continue;
            }

            CourseInstitution::query()->create([
                'tenant_id' => $context->tenant->id,
                'course_id' => $course->id,
                'institution_id' => $institution->id,
                ...$attributes,
            ]);
        }
    }
}
