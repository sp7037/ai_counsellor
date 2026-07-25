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
            $settings->metadata = array_merge($settings->metadata ?? [], $metadataUpdates);
            $settings->save();
        }

        TenantWidgetSettings::query()->firstOrCreate(['tenant_id' => $context->tenant->id]);
    }
}
