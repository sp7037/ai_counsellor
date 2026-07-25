<?php

namespace App\Services\BulkImport\Importers;

use App\Enums\Configuration\StudyMode;
use App\Models\Course;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CourseImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'courses';
    }

    public function fileName(): string
    {
        return 'courses.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $courseCode = $context->normalizer->normalizeCourseCode($row['course_code'] ?? null);

            if ($courseCode === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'course_code is required.');

                continue;
            }

            $existing = $this->findByCode($context, $courseCode);
            $catalogueStatus = $context->publicationGuard->resolveCatalogueStatus($row);
            $publishStatus = $context->publicationGuard->safePublishStatus($row['publish_status'] ?? null, $row);

            if ($publishStatus === 'draft' && strtolower((string) ($row['publish_status'] ?? '')) === 'published') {
                $context->report->recordBlockedPublish($this->fileName(), $rowNumber, 'Publication blocked by safety guard.', $courseCode);
            }

            $studyMode = $this->resolveStudyMode($row['study_mode'] ?? null);
            $slug = $context->normalizer->normalizeScalar($row['slug'] ?? null)
                ?? Str::slug((string) ($row['canonical_name'] ?? $courseCode));

            $attributes = [
                'name' => $row['canonical_name'] ?? $courseCode,
                'description' => $row['description'] ?? null,
                'duration' => $row['duration_text'] ?? null,
                'study_mode' => $studyMode?->value,
                'status' => $catalogueStatus->value,
                'slug' => $slug,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'course', $courseCode);

                if ($this->shouldWrite($context)) {
                    $existing->fill($attributes);

                    if (Schema::hasColumn('courses', 'course_code')) {
                        $existing->course_code = $courseCode;
                    }

                    if (Schema::hasColumn('courses', 'short_name')) {
                        $existing->short_name = $row['short_name'] ?? null;
                    }

                    if (Schema::hasColumn('courses', 'publish_status')) {
                        $existing->publish_status = $publishStatus;
                    }

                    $existing->save();
                }

                $context->coursesByCode[$courseCode] = $existing;

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'course', $courseCode);

            if (! $this->shouldWrite($context)) {
                $virtual = new Course([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $context->tenant->id,
                    ...$attributes,
                ]);

                if (Schema::hasColumn('courses', 'course_code')) {
                    $virtual->course_code = $courseCode;
                }

                if (Schema::hasColumn('courses', 'short_name')) {
                    $virtual->short_name = $row['short_name'] ?? null;
                }

                if (Schema::hasColumn('courses', 'publish_status')) {
                    $virtual->publish_status = $publishStatus;
                }

                $context->coursesByCode[$courseCode] = $virtual;

                continue;
            }

            $course = new Course([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $context->tenant->id,
                ...$attributes,
            ]);

            if (Schema::hasColumn('courses', 'course_code')) {
                $course->course_code = $courseCode;
            }

            if (Schema::hasColumn('courses', 'short_name')) {
                $course->short_name = $row['short_name'] ?? null;
            }

            if (Schema::hasColumn('courses', 'publish_status')) {
                $course->publish_status = $publishStatus;
            }

            $course->save();
            $context->coursesByCode[$courseCode] = $course;
        }
    }

    private function findByCode(ImportContext $context, string $courseCode): ?Course
    {
        if (Schema::hasColumn('courses', 'course_code')) {
            $match = Course::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('course_code', $courseCode)
                ->first();

            if ($match !== null) {
                return $match;
            }
        }

        return Course::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('slug', Str::slug($courseCode))
            ->first();
    }

    private function resolveStudyMode(?string $value): ?StudyMode
    {
        $value = strtolower((string) $value);

        return match (true) {
            str_contains($value, 'online') => StudyMode::Online,
            str_contains($value, 'distance') => StudyMode::Distance,
            str_contains($value, 'hybrid') => StudyMode::Hybrid,
            str_contains($value, 'self') => StudyMode::SelfStudy,
            $value === '' => null,
            default => StudyMode::Regular,
        };
    }
}
