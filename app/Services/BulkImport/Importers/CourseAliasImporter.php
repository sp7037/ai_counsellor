<?php

namespace App\Services\BulkImport\Importers;

use App\Models\KnowledgeAlias;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CourseAliasImporter extends AbstractEntityImporter
{
    public function importKey(): string
    {
        return 'course_aliases';
    }

    public function fileName(): string
    {
        return 'course_aliases.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $aliasText = $context->normalizer->normalizeScalar($row['alias'] ?? null);
            $courseCode = $context->normalizer->normalizeCourseCode($row['course_code'] ?? null);

            if ($aliasText === null || $courseCode === null) {
                $context->report->recordError($this->fileName(), $rowNumber, 'alias and course_code are required.');

                continue;
            }

            $course = $context->courseByCode($courseCode);

            if ($course === null) {
                $context->report->recordError($this->fileName(), $rowNumber, "Unknown course_code {$courseCode}.", $aliasText);

                continue;
            }

            $normalized = $context->normalizer->normalizeAlias($aliasText);
            $site = $context->siteByCode($row['site_code'] ?? null);
            $dedupeKey = implode('|', [
                $site?->id ?? 'global',
                $normalized,
                $course->id,
            ]);

            if (isset($context->seenAliasKeys[$dedupeKey])) {
                $context->report->recordSkip($this->fileName(), $rowNumber, 'Duplicate normalized alias in bundle.', $aliasText);

                continue;
            }

            $existing = KnowledgeAlias::query()
                ->where('tenant_id', $context->tenant->id)
                ->where('alias_normalized', $normalized)
                ->when(
                    $site?->id,
                    static fn ($query) => $query->where('tenant_site_id', $site->id),
                    static fn ($query) => $query->whereNull('tenant_site_id'),
                )
                ->first();

            if ($existing !== null && (int) ($existing->course_id ?? 0) === (int) $course->id) {
                $context->report->recordSkip($this->fileName(), $rowNumber, 'Normalized alias already exists.', $aliasText);
                $context->seenAliasKeys[$dedupeKey] = true;

                continue;
            }

            $status = $context->publicationGuard->resolveAliasStatus($row);
            $canonical = $row['canonical_course'] ?? $course->name;

            if ($existing !== null) {
                $context->report->recordUpdate($this->fileName(), $rowNumber, 'knowledge_alias', $aliasText);

                if ($this->shouldWrite($context)) {
                    $existing->alias = $aliasText;
                    $existing->canonical_label = $canonical;
                    $existing->status = $status;
                    $existing->priority = (int) ($row['priority'] ?? 100);
                    $existing->locale = $row['locale'] ?? null;

                    if (Schema::hasColumn('knowledge_aliases', 'course_id')) {
                        $existing->course_id = $course->id;
                    }

                    $existing->save();
                }
            } else {
                $context->report->recordInsert($this->fileName(), $rowNumber, 'knowledge_alias', $aliasText);

                if ($this->shouldWrite($context)) {
                    $alias = new KnowledgeAlias([
                        'uuid' => (string) Str::uuid(),
                        'tenant_id' => $context->tenant->id,
                        'tenant_site_id' => $site?->id,
                        'canonical_label' => $canonical,
                        'alias' => $aliasText,
                        'alias_normalized' => $normalized,
                        'locale' => $row['locale'] ?? null,
                        'status' => $status,
                        'priority' => (int) ($row['priority'] ?? 100),
                    ]);

                    if (Schema::hasColumn('knowledge_aliases', 'course_id')) {
                        $alias->course_id = $course->id;
                    }

                    $alias->save();
                }
            }

            $context->seenAliasKeys[$dedupeKey] = true;
        }
    }
}
