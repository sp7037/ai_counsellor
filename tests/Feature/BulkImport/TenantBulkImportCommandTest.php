<?php

namespace Tests\Feature\BulkImport;

use App\Models\Course;
use App\Models\EligibilityRule;
use App\Models\KnowledgeAlias;
use App\Models\KnowledgeFee;
use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeAliasResolver;
use App\Services\Knowledge\StructuredFeeResolver;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * IRME tenant bulk-import command: bundle validation, dry-run safety, commit guards, and CMS-ED fixtures.
 */
class TenantBulkImportCommandTest extends TestCase
{
    use RefreshDatabase;

    private function irmeBundlePath(): string
    {
        return base_path('documents/irme-bulk-data/IRME_AI_Counsellor_CSV_Import_Bundle_2026-07-25.zip');
    }

    /**
     * @param  array<string, string>  $fileOverrides
     */
    private function buildMinimalBundle(array $fileOverrides = [], ?array $omitFiles = null): string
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
    private function minimalBundleCsvs(): array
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

    private function withLocalEnvironment(callable $callback): mixed
    {
        $previous = $this->app['env'];
        $this->app['env'] = 'local';

        try {
            return $callback();
        } finally {
            $this->app['env'] = $previous;
        }
    }

    private function createTenantByExternalCode(string $externalCode): Tenant
    {
        return Tenant::factory()->create([
            'external_code' => $externalCode,
            'name' => 'Import Target '.$externalCode,
        ]);
    }

    private function latestImportReportJson(): ?string
    {
        $matches = glob(storage_path('app/bulk-imports/*/report.json')) ?: [];

        if ($matches === []) {
            return null;
        }

        usort($matches, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return $matches[0];
    }

    public function test_missing_required_csv_in_bundle_fails(): void
    {
        $bundle = $this->buildMinimalBundle(omitFiles: ['fees.csv']);

        $this->artisan('tenant:bulk-import', [
            'bundle' => $bundle,
            '--tenant' => 'TEST001',
            '--site' => 'TEST-MAIN',
        ])->assertFailed()
            ->expectsOutputToContain('Bundle missing required CSV files');
    }

    public function test_invalid_csv_header_fails(): void
    {
        $bundle = $this->buildMinimalBundle([
            'courses.csv' => "wrong_header,another\nCMS-ED,Primary Health Care\n",
        ]);

        $this->createTenantByExternalCode('TEST001');

        $this->artisan('tenant:bulk-import', [
            'bundle' => $bundle,
            '--tenant' => 'TEST001',
            '--site' => 'TEST-MAIN',
        ])->assertFailed()
            ->expectsOutputToContain('missing required headers');
    }

    public function test_dry_run_performs_no_database_writes(): void
    {
        if (! is_file($this->irmeBundlePath())) {
            $this->markTestSkipped('IRME bundle ZIP not present at documents/irme-bulk-data/.');
        }

        $this->createTenantByExternalCode('IRME001');
        $courseCountBefore = Course::query()->count();

        $this->artisan('tenant:bulk-import', [
            'bundle' => $this->irmeBundlePath(),
            '--tenant' => 'IRME001',
            '--site' => 'IRME-MAIN',
        ])->assertSuccessful()
            ->expectsOutputToContain('DRY-RUN mode');

        $this->assertSame($courseCountBefore, Course::query()->count());
        $this->assertFileExists($this->latestImportReportJson());
    }

    public function test_commit_without_matching_confirmation_fails(): void
    {
        if (! is_file($this->irmeBundlePath())) {
            $this->markTestSkipped('IRME bundle ZIP not present at documents/irme-bulk-data/.');
        }

        $this->withLocalEnvironment(function (): void {
            $this->artisan('tenant:bulk-import', [
                'bundle' => $this->irmeBundlePath(),
                '--tenant' => 'IRME001',
                '--site' => 'IRME-MAIN',
                '--commit' => true,
                '--confirmation' => 'WRONG',
                '--ensure-tenant' => true,
            ])->assertFailed()
                ->expectsOutputToContain('--confirmation must exactly match --tenant');
        });
    }

    public function test_commit_with_confirmation_and_ensure_tenant_imports_cms_ed_course_and_fees(): void
    {
        if (! is_file($this->irmeBundlePath())) {
            $this->markTestSkipped('IRME bundle ZIP not present at documents/irme-bulk-data/.');
        }

        $this->withLocalEnvironment(function (): void {
            $this->artisan('tenant:bulk-import', [
                'bundle' => $this->irmeBundlePath(),
                '--tenant' => 'IRME001',
                '--site' => 'IRME-MAIN',
                '--commit' => true,
                '--confirmation' => 'IRME001',
                '--ensure-tenant' => true,
            ])->assertSuccessful();

            $tenant = Tenant::query()->where('external_code', 'IRME001')->first();
            $this->assertNotNull($tenant, 'Expected tenant IRME001 to be created locally.');

            $cmsCourse = Course::query()
                ->where('tenant_id', $tenant->id)
                ->where('course_code', 'CMS-ED')
                ->first();

            $this->assertNotNull($cmsCourse);
            $this->assertSame('CMS ED', $cmsCourse->short_name);

            $publishedFees = KnowledgeFee::query()
                ->where('tenant_id', $tenant->id)
                ->where('course_id', $cmsCourse->id)
                ->where('status', 'published')
                ->orderBy('amount_minor')
                ->get();

            $this->assertCount(2, $publishedFees);
            $this->assertEqualsCanonicalizing(
                [2150000, 7000000],
                $publishedFees->pluck('amount_minor')->map(fn ($v) => (int) $v)->all(),
            );

            $this->assertStringStartsWith(
                storage_path('app/bulk-imports'),
                (string) $this->latestImportReportJson(),
            );
        });
    }

    public function test_repeat_commit_import_is_idempotent_for_cms_ed_course(): void
    {
        if (! is_file($this->irmeBundlePath())) {
            $this->markTestSkipped('IRME bundle ZIP not present at documents/irme-bulk-data/.');
        }

        $this->withLocalEnvironment(function (): void {
            $options = [
                'bundle' => $this->irmeBundlePath(),
                '--tenant' => 'IRME001',
                '--site' => 'IRME-MAIN',
                '--commit' => true,
                '--confirmation' => 'IRME001',
                '--ensure-tenant' => true,
            ];

            $this->artisan('tenant:bulk-import', $options)->assertSuccessful();
            $this->artisan('tenant:bulk-import', $options)->assertSuccessful();

            $tenant = Tenant::query()->where('external_code', 'IRME001')->firstOrFail();

            $this->assertSame(
                1,
                Course::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('course_code', 'CMS-ED')
                    ->count(),
            );
        });
    }

    public function test_tenant_isolation_for_imported_fees_and_aliases(): void
    {
        if (! is_file($this->irmeBundlePath())) {
            $this->markTestSkipped('IRME bundle ZIP not present at documents/irme-bulk-data/.');
        }

        $this->withLocalEnvironment(function (): void {
            $this->artisan('tenant:bulk-import', [
                'bundle' => $this->irmeBundlePath(),
                '--tenant' => 'IRME001',
                '--site' => 'IRME-MAIN',
                '--commit' => true,
                '--confirmation' => 'IRME001',
                '--ensure-tenant' => true,
            ])->assertSuccessful();

            $tenantA = Tenant::query()->where('external_code', 'IRME001')->firstOrFail();
            ['tenant' => $tenantB, 'user' => $ownerB] = $this->createWidgetReadyTenant([
                'external_code' => 'IRME999',
                'name' => 'Isolation Tenant B',
            ]);

            $this->withTenantContext($ownerB, $tenantB);

            $courseB = Course::query()->create([
                'tenant_id' => $tenantB->id,
                'tenant_id' => $tenantB->id,
                'course_code' => 'SECRET-COURSE',
                'short_name' => 'Secret Course',
                'name' => 'Secret Course Programme',
                'slug' => 'secret-course',
                'status' => 'active',
            ]);

            KnowledgeFee::query()->create([
                'tenant_id' => $tenantB->id,
                'label' => 'Secret fee',
                'variant_label' => 'Secret variant',
                'fee_type' => 'exact',
                'amount_minor' => 9999900,
                'currency' => 'INR',
                'course_id' => $courseB->id,
                'status' => 'published',
                'published_at' => now(),
            ]);

            app(KnowledgeAliasResolver::class)->createAlias($tenantB, [
                'canonical_label' => 'Secret Course',
                'alias' => 'cms ed',
                'course_id' => $courseB->id,
                'status' => KnowledgeAlias::STATUS_ACTIVE,
                'priority' => 200,
            ]);

            app(TenantContext::class)->clear();

            $resolver = app(KnowledgeAliasResolver::class);
            $feesA = app(StructuredFeeResolver::class);
            $siteAId = $tenantA->sites()
                ->where('name', 'IRME Institute Main Website')
                ->value('id') ?? $tenantA->sites()->value('id');

            $aliasA = $resolver->resolve($tenantA, 'cms ed fee', $siteAId);
            $aliasB = $resolver->resolve($tenantB, 'cms ed fee');

            $this->assertSame('Primary Health Care (CMS ED)', $aliasA['hits'][0]['canonical_label'] ?? null);
            $this->assertSame('Secret Course', $aliasB['hits'][0]['canonical_label'] ?? null);

            $courseA = Course::query()
                ->where('tenant_id', $tenantA->id)
                ->where('course_code', 'CMS-ED')
                ->firstOrFail();

            $publishedA = $feesA->publishedFeesForCourse($tenantA, (int) $courseA->id);
            $publishedB = $feesA->publishedFeesForCourse($tenantB, (int) $courseB->id);

            $this->assertCount(2, $publishedA);
            $this->assertCount(1, $publishedB);
            $this->assertTrue($publishedA->pluck('amount_minor')->contains(2150000));
            $this->assertTrue($publishedB->pluck('amount_minor')->contains(9999900));
            $this->assertFalse($publishedA->pluck('amount_minor')->contains(9999900));
        });
    }

    public function test_conflicting_cms_ed_eligibility_stays_draft_after_import(): void
    {
        if (! is_file($this->irmeBundlePath())) {
            $this->markTestSkipped('IRME bundle ZIP not present at documents/irme-bulk-data/.');
        }

        $this->withLocalEnvironment(function (): void {
            $this->artisan('tenant:bulk-import', [
                'bundle' => $this->irmeBundlePath(),
                '--tenant' => 'IRME001',
                '--site' => 'IRME-MAIN',
                '--commit' => true,
                '--confirmation' => 'IRME001',
                '--ensure-tenant' => true,
            ])->assertSuccessful();

            $tenant = Tenant::query()->where('external_code', 'IRME001')->firstOrFail();
            $cmsCourse = Course::query()
                ->where('tenant_id', $tenant->id)
                ->where('course_code', 'CMS-ED')
                ->firstOrFail();

            $rules = EligibilityRule::query()
                ->where('tenant_id', $tenant->id)
                ->where('course_id', $cmsCourse->id)
                ->get();

            $this->assertGreaterThanOrEqual(2, $rules->count());

            foreach ($rules as $rule) {
                $this->assertSame('draft', $rule->status->value ?? (string) $rule->status);
            }
        });
    }

    public function test_invalid_utf8_and_invalid_amount_are_reported(): void
    {
        $invalidUtf8 = "course_code,canonical_name\nCMS-ED,Primary Health Care \xFF\n";
        $invalidAmountBundle = $this->buildMinimalBundle([
            'courses.csv' => $invalidUtf8,
        ]);

        $this->createTenantByExternalCode('TEST001');

        $this->artisan('tenant:bulk-import', [
            'bundle' => $invalidAmountBundle,
            '--tenant' => 'TEST001',
            '--site' => 'TEST-MAIN',
        ])->assertFailed()
            ->expectsOutputToContain('invalid UTF-8');

        $badFeeBundle = $this->buildMinimalBundle([
            'fees.csv' => <<<'CSV'
course_code,variant_label,currency,amount_minor_units,amount_rupees
CMS-ED,Broken Fee,INR,,not-a-number
CSV,
        ]);

        $reportsBefore = glob(storage_path('app/bulk-imports/*/report.json')) ?: [];

        $this->artisan('tenant:bulk-import', [
            'bundle' => $badFeeBundle,
            '--tenant' => 'TEST001',
            '--site' => 'TEST-MAIN',
        ])->assertFailed();

        $reportsAfter = glob(storage_path('app/bulk-imports/*/report.json')) ?: [];
        $newReports = array_values(array_diff($reportsAfter, $reportsBefore));
        $this->assertNotEmpty($newReports);

        $reportPath = $newReports[0];
        $this->assertStringContainsString('storage', str_replace('\\', '/', $reportPath));

        $report = json_decode((string) file_get_contents($reportPath), true);
        $this->assertIsArray($report);
        $this->assertGreaterThan(0, $report['errors'] ?? 0);

        $messages = collect($report['entries'] ?? [])->pluck('message')->implode(' ');
        $this->assertStringContainsString('Invalid fee amount', $messages);
    }

    public function test_report_json_is_written_under_storage_bulk_imports(): void
    {
        $bundle = $this->buildMinimalBundle();
        $this->createTenantByExternalCode('TEST001');

        $this->artisan('tenant:bulk-import', [
            'bundle' => $bundle,
            '--tenant' => 'TEST001',
            '--site' => 'TEST-MAIN',
        ])->assertSuccessful()
            ->expectsOutputToContain('JSON report:');

        $matches = glob(storage_path('app/bulk-imports/*/report.json')) ?: [];
        $this->assertNotEmpty($matches);

        $payload = null;
        $jsonPath = null;
        foreach (array_reverse($matches) as $path) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (($decoded['tenant_identifier'] ?? null) === 'TEST001' && ($decoded['dry_run'] ?? false) === true) {
                $payload = $decoded;
                $jsonPath = $path;
                break;
            }
        }

        $this->assertNotNull($jsonPath);
        $this->assertFileExists($jsonPath);
        $this->assertStringContainsString('bulk-imports', str_replace('\\', '/', (string) $jsonPath));
        $this->assertIsArray($payload);
        $this->assertTrue($payload['dry_run'] ?? false);
        $this->assertSame('TEST001', $payload['tenant_identifier'] ?? null);
    }
}
