<?php

namespace App\Services\BulkImport\Importers;

use App\Models\EligibilityRule;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class EligibilityImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'eligibility';
    }

    public function fileName(): string
    {
        return 'eligibility.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $eligibilityCode = $context->normalizer->normalizeScalar($row['eligibility_code'] ?? null);
            $courseCode = $context->normalizer->normalizeCourseCode($row['course_code'] ?? null);

            if ($courseCode === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'course_code is required.');

                continue;
            }

            $course = $context->courseByCode($courseCode);

            if ($course === null) {
                $context->report->recordError($this->fileName(), $rowNumber, "Unknown course_code {$courseCode}.", $eligibilityCode);

                continue;
            }

            $status = $context->publicationGuard->resolvePublishableStatus($row);
            $isCmsConflict = strtoupper($courseCode) === 'CMS-ED'
                || str_contains(strtolower(implode(' ', $row)), 'conflict');

            if ($isCmsConflict || $context->publicationGuard->blocksPublication($row)) {
                $status = \App\Enums\Knowledge\KnowledgePublishableStatus::Draft;
                $context->report->recordBlockedPublish($this->fileName(), $rowNumber, 'CMS ED or conflict row kept draft.', $eligibilityCode);
            }

            $title = trim(($row['course_name'] ?? $course->name).' eligibility');
            $required = trim(implode("\n", array_filter([
                $row['minimum_qualification'] ?? null,
                ($row['subjects_or_stream'] ?? null) ? 'Subjects/stream: '.$row['subjects_or_stream'] : null,
                $row['other_requirements'] ?? null,
            ])));

            $existing = $course->id !== null
                ? $this->findExisting($context, $eligibilityCode, $course->id, $required)
                : null;

            $attributes = [
                'title' => $title,
                'course_id' => $course->id,
                'required_criteria' => $required !== '' ? $required : null,
                'priority' => (int) ($row['priority'] ?? 100),
                'status' => $status->value,
            ];

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'eligibility_rule', $eligibilityCode ?? $courseCode);

                if ($this->shouldWrite($context)) {
                    $existing->fill($attributes);

                    if (Schema::hasColumn('eligibility_rules', 'eligibility_code') && $eligibilityCode !== null) {
                        $existing->eligibility_code = $eligibilityCode;
                    }

                    if (Schema::hasColumn('eligibility_rules', 'verification_notes')) {
                        $existing->verification_notes = $row['notes'] ?? $row['verification_status'] ?? null;
                    }

                    $existing->save();
                }

                continue;
            }

            $context->report->recordInsert($this->fileName(), $rowNumber, 'eligibility_rule', $eligibilityCode ?? $courseCode);

            if (! $this->shouldWrite($context)) {
                continue;
            }

            $rule = new EligibilityRule([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $context->tenant->id,
                ...$attributes,
            ]);

            if (Schema::hasColumn('eligibility_rules', 'eligibility_code') && $eligibilityCode !== null) {
                $rule->eligibility_code = $eligibilityCode;
            }

            if (Schema::hasColumn('eligibility_rules', 'verification_notes')) {
                $rule->verification_notes = $row['notes'] ?? $row['verification_status'] ?? null;
            }

            $rule->save();
        }
    }

    private function findExisting(ImportContext $context, ?string $code, int $courseId, string $required): ?EligibilityRule
    {
        if ($code !== null && Schema::hasColumn('eligibility_rules', 'eligibility_code')) {
            $match = EligibilityRule::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('eligibility_code', $code)
                ->first();

            if ($match !== null) {
                return $match;
            }
        }

        return EligibilityRule::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('course_id', $courseId)
            ->where('required_criteria', $required)
            ->first();
    }
}
