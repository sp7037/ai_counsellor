<?php

namespace App\Services\BulkImport;

class BulkImportSchemas
{
    public const REFERENCE_FILES = [
        'tenant_config.csv',
        'original_export.csv',
        'import_mapping.csv',
        'data_dictionary.csv',
        'README.txt',
        'CURSOR_BULK_IMPORT_PROMPT.txt',
    ];

    /**
     * @return list<array{key: string, file: string, required: list<string>}>
     */
    public static function importOrder(): array
    {
        return [
            ['key' => 'sites', 'file' => 'sites.csv', 'required' => ['site_code', 'site_name', 'domain', 'tenant_code', 'status']],
            ['key' => 'institutions', 'file' => 'institutions.csv', 'required' => ['institution_code', 'institution_name']],
            ['key' => 'locations', 'file' => 'locations.csv', 'required' => ['location_code', 'city', 'state', 'country']],
            ['key' => 'courses', 'file' => 'courses.csv', 'required' => ['course_code', 'canonical_name']],
            ['key' => 'course_aliases', 'file' => 'course_aliases.csv', 'required' => ['alias', 'course_code']],
            ['key' => 'services', 'file' => 'services.csv', 'required' => ['service_code', 'service_name']],
            ['key' => 'office_hours', 'file' => 'office_hours.csv', 'required' => ['day']],
            ['key' => 'assistant_widget', 'file' => 'assistant_widget.csv', 'required' => ['setting_group', 'setting_key', 'setting_value']],
            ['key' => 'course_availability', 'file' => 'course_availability.csv', 'required' => ['course_code', 'site_code', 'institution_code']],
            ['key' => 'fees', 'file' => 'fees.csv', 'required' => ['course_code', 'variant_label', 'currency', 'amount_minor_units']],
            ['key' => 'eligibility', 'file' => 'eligibility.csv', 'required' => ['course_code', 'minimum_qualification']],
            ['key' => 'documents', 'file' => 'documents.csv', 'required' => ['document_code', 'title', 'document_type']],
            ['key' => 'knowledge_items', 'file' => 'knowledge_items_cleaned.csv', 'required' => ['type', 'title', 'body_clean']],
        ];
    }

    /**
     * @return list<string>
     */
    public static function requiredBundleFiles(): array
    {
        return array_map(
            static fn (array $entry): string => $entry['file'],
            self::importOrder(),
        );
    }

    /**
     * @return list<string>|null
     */
    public static function requiredHeaders(string $file): ?array
    {
        foreach (self::importOrder() as $entry) {
            if ($entry['file'] === $file) {
                return $entry['required'];
            }
        }

        if ($file === 'tenant_config.csv') {
            return ['tenant_code', 'tenant_name'];
        }

        return null;
    }

    public static function importKeyForFile(string $file): ?string
    {
        foreach (self::importOrder() as $entry) {
            if ($entry['file'] === $file) {
                return $entry['key'];
            }
        }

        return null;
    }
}
