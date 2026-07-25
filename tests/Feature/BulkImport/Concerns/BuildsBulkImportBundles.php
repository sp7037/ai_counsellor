<?php

namespace Tests\Feature\BulkImport\Concerns;

use App\Models\Tenant;
use Illuminate\Support\Facades\File;
use ZipArchive;

trait BuildsBulkImportBundles
{
    /**
     * @param  array<string, string>  $fileOverrides
     */
    protected function buildMinimalBundle(array $fileOverrides = [], ?array $omitFiles = null): string
    {
        $directory = storage_path('app/testing/bulk-import-'.uniqid());
        File::ensureDirectoryExists($directory);

        $files = array_merge($this->minimalBundleCsvs(), $fileOverrides);

        if ($omitFiles !== null) {
            foreach ($omitFiles as $omit) {
                unset($files[$omit]);
            }
        }

        $zipPath = $directory.'/bundle.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        register_shutdown_function(static function () use ($directory): void {
            if (! is_dir($directory)) {
                return;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }

            @rmdir($directory);
        });

        return $zipPath;
    }

    /**
     * @return array<string, string>
     */
    protected function minimalBundleCsvs(): array
    {
        return [
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
TEST001,Test Import Tenant
CSV,
            'sites.csv' => <<<'CSV'
site_code,site_name,domain,tenant_code,status
TEST-MAIN,Test Site,example.test,TEST001,active
CSV,
            'institutions.csv' => <<<'CSV'
institution_code,institution_name
TEST-INST,Test Institution
CSV,
            'locations.csv' => <<<'CSV'
location_code,city,state,country
TEST-LOC,Deoband,Uttar Pradesh,India
CSV,
            'courses.csv' => <<<'CSV'
course_code,canonical_name
CMS-ED,Primary Health Care (CMS ED)
CSV,
            'course_aliases.csv' => <<<'CSV'
alias,course_code
CMS ED,CMS-ED
CSV,
            'services.csv' => <<<'CSV'
service_code,service_name
TEST-SVC,Test Service
CSV,
            'office_hours.csv' => <<<'CSV'
day
Monday
CSV,
            'assistant_widget.csv' => <<<'CSV'
setting_group,setting_key,setting_value
Assistant,assistant_name,Test
CSV,
            'course_availability.csv' => <<<'CSV'
course_code,site_code,institution_code
CMS-ED,TEST-MAIN,TEST-INST
CSV,
            'fees.csv' => <<<'CSV'
course_code,variant_label,currency,amount_minor_units
CMS-ED,Standard,INR,2150000
CSV,
            'eligibility.csv' => <<<'CSV'
course_code,minimum_qualification
CMS-ED,Class 10 pass
CSV,
            'documents.csv' => <<<'CSV'
document_code,title,document_type
TEST-DOC,Test Document,syllabus
CSV,
            'knowledge_items_cleaned.csv' => <<<'CSV'
type,title,body_clean
faq,Test FAQ,Test body
CSV,
        ];
    }

    protected function withLocalEnvironment(callable $callback): mixed
    {
        $previous = $this->app['env'];
        $this->app['env'] = 'local';

        try {
            return $callback();
        } finally {
            $this->app['env'] = $previous;
        }
    }

    protected function withProductionEnvironment(callable $callback): mixed
    {
        $previous = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            return $callback();
        } finally {
            $this->app['env'] = $previous;
        }
    }

    protected function createTenantByExternalCode(string $externalCode, array $attributes = []): Tenant
    {
        return Tenant::factory()->create(array_merge([
            'external_code' => $externalCode,
            'name' => 'Import Target '.$externalCode,
        ], $attributes));
    }

    protected function createTenantSiteWithCode(Tenant $tenant, string $siteCode, array $attributes = []): \App\Models\TenantSite
    {
        return $tenant->sites()->create(array_merge([
            'uuid' => (string) str()->uuid(),
            'name' => $siteCode.' Site',
            'type' => \App\Enums\Tenancy\TenantSiteType::Website->value,
            'primary_domain' => strtolower($siteCode).'.example.test',
            'status' => \App\Enums\Tenancy\TenantSiteStatus::Active->value,
            'metadata' => ['site_code' => $siteCode],
            'is_default' => true,
        ], $attributes));
    }

    protected function commitBulkImport(string $bundle, string $tenantCode, string $siteCode, bool $ensureTenant = false): void
    {
        $options = [
            'bundle' => $bundle,
            '--tenant' => $tenantCode,
            '--site' => $siteCode,
            '--commit' => true,
            '--confirmation' => $tenantCode,
        ];

        if ($ensureTenant) {
            $options['--ensure-tenant'] = true;
        }

        $this->artisan('tenant:bulk-import', $options)->assertSuccessful();
    }

    protected function dryRunBulkImport(string $bundle, string $tenantCode, string $siteCode, bool $ensureTenant = false): void
    {
        $options = [
            'bundle' => $bundle,
            '--tenant' => $tenantCode,
            '--site' => $siteCode,
        ];

        if ($ensureTenant) {
            $options['--ensure-tenant'] = true;
        }

        $this->artisan('tenant:bulk-import', $options)->assertSuccessful();
    }

    protected function latestImportReportJson(?string $tenantIdentifier = null): ?string
    {
        $matches = glob(storage_path('app/bulk-imports/*/report.json')) ?: [];

        if ($matches === []) {
            return null;
        }

        usort($matches, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        if ($tenantIdentifier === null) {
            return $matches[0];
        }

        foreach ($matches as $path) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (($decoded['tenant_identifier'] ?? null) === $tenantIdentifier) {
                return $path;
            }
        }

        return $matches[0];
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeReportAfter(callable $callback, ?string $tenantIdentifier = null): array
    {
        $before = glob(storage_path('app/bulk-imports/*/report.json')) ?: [];

        $callback();

        $after = glob(storage_path('app/bulk-imports/*/report.json')) ?: [];
        $newReports = array_values(array_diff($after, $before));

        $path = $newReports !== []
            ? $newReports[array_key_last($newReports)]
            : $this->latestImportReportJson($tenantIdentifier);

        $this->assertNotNull($path);

        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeLatestReport(?string $tenantIdentifier = null): array
    {
        $path = $this->latestImportReportJson($tenantIdentifier);
        $this->assertNotNull($path);

        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
