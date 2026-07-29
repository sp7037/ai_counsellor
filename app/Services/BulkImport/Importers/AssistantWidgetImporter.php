<?php

namespace App\Services\BulkImport\Importers;

use App\Models\TenantSettings;
use App\Models\TenantWidgetSettings;
use App\Services\BulkImport\AbstractEntityImporter;
use App\Services\BulkImport\ImportContext;

class AssistantWidgetImporter extends AbstractEntityImporter
{
    private const TENANT_SETTINGS_MAP = [
        'Assistant' => [
            'assistant_name' => 'assistant_name',
        ],
    ];

    private const METADATA_MAP = [
        'Assistant' => [
            'primary_language' => 'primary_language',
            'response_priority' => 'response_priority',
            'course_resolution_precedence' => 'course_resolution_precedence',
        ],
        'Branding' => [
            'powered_by_text' => 'powered_by_text',
        ],
        'Lead collection' => [
            'required_fields' => 'lead_required_fields',
        ],
    ];

    public function importKey(): string
    {
        return 'assistant_widget';
    }

    public function fileName(): string
    {
        return 'assistant_widget.csv';
    }

    public function import(array $rows, ImportContext $context): void
    {
        $settingsUpdates = [];
        $metadataUpdates = [];

        foreach ($rows as $row) {
            $row = $context->normalizer->normalizeRow($row);
            $rowNumber = (int) $row['__row'];
            $group = $row['setting_group'] ?? '';
            $key = $row['setting_key'] ?? '';
            $value = $row['setting_value'] ?? null;

            if ($value === null || $value === '') {
                $context->report->recordSkip($this->fileName(), $rowNumber, 'Empty setting_value.');

                continue;
            }

            if ($context->publicationGuard->blocksPublication($row)) {
                $context->report->recordBlockedPublish($this->fileName(), $rowNumber, 'Setting blocked by publication guard.', "{$group}/{$key}");
            }

            if (isset(self::TENANT_SETTINGS_MAP[$group][$key])) {
                $settingsUpdates[self::TENANT_SETTINGS_MAP[$group][$key]] = $value;
            }

            if (isset(self::METADATA_MAP[$group][$key])) {
                $metadataUpdates[self::METADATA_MAP[$group][$key]] = $value;
            }

            $context->report->recordUpdate($this->fileName(), $rowNumber, 'tenant_settings', "{$group}/{$key}");
        }

        if (! $this->shouldWrite($context)) {
            return;
        }

        if ($settingsUpdates !== [] || $metadataUpdates !== []) {
            $settings = TenantSettings::query()->firstOrCreate(['tenant_id' => $context->tenant->id]);
            $settings->fill($settingsUpdates);
            $mergedMetadata = array_merge($settings->metadata ?? [], $metadataUpdates);

            if (isset($metadataUpdates['lead_required_fields'])) {
                $mapped = $this->mapLeadRequiredFields($metadataUpdates['lead_required_fields']);
                if ($mapped !== []) {
                    $progressive = is_array($mergedMetadata['progressive_qualification'] ?? null)
                        ? $mergedMetadata['progressive_qualification']
                        : [];
                    $progressive['required_fields'] = $mapped;
                    $progressive['contact_ready_fields'] = $mapped;
                    foreach (['location', 'interested_entity', 'class_12_passing_year', 'class_12_subjects', 'email', 'preferred_contact_time', 'start_timeline'] as $field) {
                        if (in_array($field, $mapped, true)) {
                            $progressive[$field.'_required'] = true;
                        }
                    }
                    $mergedMetadata['progressive_qualification'] = $progressive;
                }
            }

            $settings->metadata = $mergedMetadata;
            $settings->save();
        }

        TenantWidgetSettings::query()->firstOrCreate(['tenant_id' => $context->tenant->id]);
    }

    /**
     * @return list<string>
     */
    private function mapLeadRequiredFields(mixed $raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $parts = preg_split('/[|,]+/', $raw) ?: [];
        } else {
            return [];
        }

        $map = [
            'name' => 'full_name',
            'full_name' => 'full_name',
            'visitor' => 'full_name',
            'mobile' => 'mobile',
            'phone' => 'mobile',
            'city' => 'location',
            'location' => 'location',
            'course' => 'interested_entity',
            'interested_entity' => 'interested_entity',
            'programme' => 'interested_entity',
            'email' => 'email',
            'preferred_contact_time' => 'preferred_contact_time',
            'start_timeline' => 'start_timeline',
            'passing_year' => 'class_12_passing_year',
            'class_12_passing_year' => 'class_12_passing_year',
            '12th_year' => 'class_12_passing_year',
            'subjects' => 'class_12_subjects',
            'class_12_subjects' => 'class_12_subjects',
            '12th_subjects' => 'class_12_subjects',
        ];

        $out = [];
        foreach ($parts as $part) {
            $key = strtolower(trim((string) $part));
            if ($key === '' || ! isset($map[$key])) {
                continue;
            }
            $out[] = $map[$key];
        }

        $out = array_values(array_unique($out));

        if (in_array('location', $out, true)
            && in_array('interested_entity', $out, true)
            && ! in_array('class_12_passing_year', $out, true)
            && ! in_array('class_12_subjects', $out, true)
        ) {
            $insertAt = array_search('location', $out, true);
            $insertAt = $insertAt === false ? count($out) : $insertAt + 1;
            array_splice($out, $insertAt, 0, ['class_12_passing_year', 'class_12_subjects']);
        }

        return $out;
    }
}
