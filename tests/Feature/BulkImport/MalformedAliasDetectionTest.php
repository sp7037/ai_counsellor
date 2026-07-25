<?php

namespace Tests\Feature\BulkImport;

use App\Models\Course;
use App\Models\KnowledgeAlias;
use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeAliasResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BulkImport\Concerns\BuildsBulkImportBundles;
use Tests\TestCase;

/**
 * Malformed combined CMS ED aliases are reported but never auto-disabled.
 */
class MalformedAliasDetectionTest extends TestCase
{
    use BuildsBulkImportBundles;
    use RefreshDatabase;

    /** @var list<string> */
    private const VALID_CMS_ED_ALIASES = [
        'CMS ED',
        'CMSED',
        'CMS-ED',
        'CMS course',
        'Primary Health Care',
        'Primary Health Care CMS ED',
        'Community Medical Service and Essential Drugs',
        'CMS ki fee',
        'CMS ED fee',
        'CMS ED fees',
        'CMSED fee',
        'CMSED fees',
    ];

    private function cmsEdAliasBundle(): string
    {
        $rows = ["alias,course_code,status"];
        foreach (self::VALID_CMS_ED_ALIASES as $alias) {
            $escaped = str_contains($alias, ',') ? '"'.$alias.'"' : $alias;
            $rows[] = $escaped.',CMS-ED,active';
        }

        return $this->buildMinimalBundle([
            'course_aliases.csv' => implode("\n", $rows)."\n",
        ]);
    }

    /**
     * @return array{malformed: KnowledgeAlias}
     */
    private function seedMalformedAlias(Tenant $tenant, Course $course): array
    {
        $siteId = $tenant->sites()->where('metadata->site_code', 'TEST-MAIN')->value('id');

        $malformedText = implode(' | ', [
            'CMS ED',
            'CMSED',
            'CMS-ED',
            'CMS course',
            'Primary Health Care',
            'Primary Health Care CMS ED',
            'Community Medical Service and Essential Drugs',
            'CMS ki fee',
            'CMS ED fee',
            'CMS ED fees',
            'CMSED fee',
            'CMSED fees',
        ]);

        $malformed = app(KnowledgeAliasResolver::class)->createAlias($tenant, [
            'canonical_label' => 'Primary Health Care (CMS ED)',
            'alias' => $malformedText,
            'course_id' => $course->id,
            'tenant_site_id' => $siteId,
            'status' => KnowledgeAlias::STATUS_ACTIVE,
            'priority' => 50,
        ]);

        return compact('malformed');
    }

    public function test_malformed_alias_detected_after_domain_based_site_matching(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        $site = $tenant->sites()->create([
            'uuid' => (string) str()->uuid(),
            'name' => 'Live Site',
            'type' => \App\Enums\Tenancy\TenantSiteType::Website->value,
            'primary_domain' => 'irme.in',
            'status' => \App\Enums\Tenancy\TenantSiteStatus::Active->value,
            'metadata' => [],
            'is_default' => true,
        ]);

        $malformedText = 'CMS ED CMSED CMS-ED CMS course Primary Health Care Primary Health Care CMS ED Community Medical Service and Essential Drugs cms ki fee cms ed fees cmsed fees';
        $malformed = app(KnowledgeAliasResolver::class)->createAlias($tenant, [
            'canonical_label' => 'Primary Health Care (CMS ED)',
            'alias' => $malformedText,
            'course_id' => null,
            'tenant_site_id' => $site->id,
            'status' => KnowledgeAlias::STATUS_ACTIVE,
            'priority' => 50,
        ]);

        $unrelated = app(KnowledgeAliasResolver::class)->createAlias($tenant, [
            'canonical_label' => 'Admissions',
            'alias' => 'admissions office hours',
            'course_id' => null,
            'tenant_site_id' => $site->id,
            'status' => KnowledgeAlias::STATUS_ACTIVE,
            'priority' => 10,
        ]);

        $bundle = $this->buildMinimalBundle([
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
IRME001,IRME INSTITUTE
CSV,
            'sites.csv' => <<<'CSV'
site_code,site_name,domain,tenant_code,status,default_site
IRME-MAIN,IRME Main,https://www.irme.in/,IRME001,active,yes
CSV,
            'course_aliases.csv' => <<<'CSV'
alias,course_code,status
CMS ED,CMS-ED,active
CMSED,CMS-ED,active
CMS course,CMS-ED,active
CSV,
        ]);

        $report = $this->decodeReportAfter(function () use ($bundle): void {
            $this->dryRunBulkImport($bundle, 'irme001', 'IRME-MAIN');
        }, 'irme001');

        $this->assertTrue($report['resolution']['site']['matched_existing_site'] ?? false);
        $this->assertSame('normalized_domain', $report['resolution']['site']['matched_by'] ?? null);

        $warnings = collect($report['entries'] ?? [])
            ->where('action', 'legacy_warning')
            ->where('reason', 'legacy_malformed_combined_alias');
        $this->assertGreaterThan(0, $warnings->count());
        $this->assertStringContainsString(
            'disable manually',
            (string) data_get($warnings->first(), 'details.recommended_action'),
        );

        $malformed->refresh();
        $unrelated->refresh();
        $this->assertSame(KnowledgeAlias::STATUS_ACTIVE, $malformed->status);
        $this->assertSame(KnowledgeAlias::STATUS_ACTIVE, $unrelated->status);
    }

    public function test_dry_run_reports_legacy_malformed_combined_alias_warning(): void
    {
        $this->createTenantByExternalCode('TEST001');
        $tenant = Tenant::query()->where('external_code', 'TEST001')->firstOrFail();
        $this->createTenantSiteWithCode($tenant, 'TEST-MAIN');

        $bundle = $this->cmsEdAliasBundle();

        $this->withLocalEnvironment(function () use ($bundle): void {
            $this->commitBulkImport($bundle, 'TEST001', 'TEST-MAIN');
        });

        $course = Course::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_code', 'CMS-ED')
            ->firstOrFail();

        $this->seedMalformedAlias($tenant, $course);

        $report = $this->decodeReportAfter(function () use ($bundle): void {
            $this->withLocalEnvironment(function () use ($bundle): void {
                $this->dryRunBulkImport($bundle, 'TEST001', 'TEST-MAIN');
            });
        }, 'TEST001');

        $warnings = collect($report['entries'] ?? [])
            ->where('action', 'legacy_warning')
            ->where('reason', 'legacy_malformed_combined_alias')
            ->values();

        $this->assertGreaterThan(0, $warnings->count());
    }

    public function test_commit_import_reports_malformed_alias_and_keeps_valid_aliases_active(): void
    {
        $this->createTenantByExternalCode('TEST001');
        $tenant = Tenant::query()->where('external_code', 'TEST001')->firstOrFail();
        $this->createTenantSiteWithCode($tenant, 'TEST-MAIN');

        $bundle = $this->cmsEdAliasBundle();

        $this->withLocalEnvironment(function () use ($bundle): void {
            $this->commitBulkImport($bundle, 'TEST001', 'TEST-MAIN');
        });

        $tenant->refresh();
        $course = Course::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_code', 'CMS-ED')
            ->firstOrFail();

        ['malformed' => $malformed] = $this->seedMalformedAlias($tenant, $course);

        $report = $this->decodeReportAfter(function () use ($bundle): void {
            $this->withLocalEnvironment(function () use ($bundle): void {
                $this->dryRunBulkImport($bundle, 'TEST001', 'TEST-MAIN');
            });
        }, 'TEST001');

        $this->assertTrue(
            collect($report['entries'] ?? [])->contains(
                fn (array $entry): bool => ($entry['action'] ?? null) === 'legacy_warning'
                    && ($entry['reason'] ?? null) === 'legacy_malformed_combined_alias',
            ),
        );

        foreach (self::VALID_CMS_ED_ALIASES as $aliasText) {
            if ($aliasText === 'CMS-ED') {
                continue;
            }

            $normalized = app(KnowledgeAliasResolver::class)->normalizeAlias($aliasText);
            $alias = KnowledgeAlias::query()
                ->where('tenant_id', $tenant->id)
                ->where('alias_normalized', $normalized)
                ->first();

            $this->assertNotNull($alias, "Expected valid alias to exist for normalized form: {$normalized}");
            $this->assertSame(KnowledgeAlias::STATUS_ACTIVE, $alias->status);
        }

        $malformed->refresh();
        $this->assertSame(KnowledgeAlias::STATUS_ACTIVE, $malformed->status);
    }

    public function test_disable_malformed_alias_command_disables_only_selected_alias(): void
    {
        $this->createTenantByExternalCode('TEST001');
        $tenant = Tenant::query()->where('external_code', 'TEST001')->firstOrFail();
        $this->createTenantSiteWithCode($tenant, 'TEST-MAIN');

        $bundle = $this->cmsEdAliasBundle();

        $this->withLocalEnvironment(function () use ($bundle): void {
            $this->commitBulkImport($bundle, 'TEST001', 'TEST-MAIN');
        });

        $course = Course::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_code', 'CMS-ED')
            ->firstOrFail();

        ['malformed' => $malformed] = $this->seedMalformedAlias($tenant, $course);
        $validAlias = KnowledgeAlias::query()
            ->where('tenant_id', $tenant->id)
            ->where('alias', 'CMS ED')
            ->firstOrFail();

        $this->artisan('tenant:disable-malformed-alias', [
            '--tenant' => 'TEST001',
            '--site' => 'TEST-MAIN',
            '--id' => $malformed->id,
            '--confirmation' => 'TEST001',
        ])->assertSuccessful();

        $malformed->refresh();
        $validAlias->refresh();

        $this->assertSame(KnowledgeAlias::STATUS_DISABLED, $malformed->status);
        $this->assertSame(KnowledgeAlias::STATUS_ACTIVE, $validAlias->status);

        $activeAliasCount = KnowledgeAlias::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', KnowledgeAlias::STATUS_ACTIVE)
            ->count();

        $this->assertGreaterThanOrEqual(11, $activeAliasCount);
    }
}
