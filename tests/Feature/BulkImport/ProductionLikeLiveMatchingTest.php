<?php

namespace Tests\Feature\BulkImport;

use App\Enums\Configuration\CatalogueStatus;
use App\Enums\Knowledge\KnowledgeFeeType;
use App\Enums\Knowledge\KnowledgePublishableStatus;
use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Knowledge\KnowledgeItemType;
use App\Enums\Tenancy\TenantSiteStatus;
use App\Enums\Tenancy\TenantSiteType;
use App\Models\Course;
use App\Models\Institution;
use App\Models\KnowledgeAlias;
use App\Models\KnowledgeFee;
use App\Models\KnowledgeItem;
use App\Models\Tenant;
use App\Models\TenantSite;
use App\Services\Knowledge\KnowledgeAliasResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BulkImport\Concerns\BuildsBulkImportBundles;
use Tests\TestCase;

/**
 * Production-like IRME dry-run/commit matching: blank site/institution codes, legacy fees, malformed alias.
 */
class ProductionLikeLiveMatchingTest extends TestCase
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

    private function productionLikeBundle(): string
    {
        $aliasRows = ['alias,course_code,status'];
        foreach (self::VALID_CMS_ED_ALIASES as $alias) {
            $escaped = str_contains($alias, ',') ? '"'.$alias.'"' : $alias;
            $aliasRows[] = $escaped.',CMS-ED,active';
        }

        $knowledgeRows = ['type,title,body_clean,status'];
        for ($i = 1; $i <= 96; $i++) {
            $knowledgeRows[] = 'faq,"IRME FAQ '.$i.'","Answer body '.$i.'",published';
        }

        return $this->buildMinimalBundle([
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
IRME001,IRME INSTITUTE
CSV,
            'sites.csv' => <<<'CSV'
site_code,site_name,domain,tenant_code,status,default_site
IRME-MAIN,IRME Institute Main Website,https://www.irme.in/,IRME001,active,yes
CSV,
            'institutions.csv' => <<<'CSV'
institution_code,institution_name,city,state,country,status
IRME-DEOBAND,IRME INSTITUTE,Deoband,Uttar Pradesh,India,active
IRME-JUNGPURA,IRME Jungpura Centre,New Delhi,Delhi,India,draft
CSV,
            'courses.csv' => <<<'CSV'
course_code,canonical_name,short_name,status
CMS-ED,Primary Health Care (CMS ED),CMS ED,active
CSV,
            'course_aliases.csv' => implode("\n", $aliasRows)."\n",
            'course_availability.csv' => <<<'CSV'
course_code,site_code,institution_code,status
CMS-ED,IRME-MAIN,IRME-DEOBAND,draft
CSV,
            'fees.csv' => <<<'CSV'
course_code,fee_code,variant_label,currency,amount_minor_units,status
CMS-ED,CMS-ED-FEE-1,IRME Institute Direct Programme,INR,2150000,published
CMS-ED,CMS-ED-FEE-2,University Partner Diploma Option,INR,7000000,published
CSV,
            'knowledge_items_cleaned.csv' => implode("\n", $knowledgeRows)."\n",
        ]);
    }

    /**
     * @return array{tenant: Tenant, site: TenantSite, institution: Institution, fee1: KnowledgeFee, fee2: KnowledgeFee, malformed: KnowledgeAlias}
     */
    private function seedProductionLikeTenant(): array
    {
        $tenant = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);

        $site = $tenant->sites()->create([
            'uuid' => (string) str()->uuid(),
            'name' => 'IRME Live Widget Site',
            'type' => TenantSiteType::Website->value,
            'primary_domain' => 'irme.in',
            'status' => TenantSiteStatus::Active->value,
            'metadata' => [],
            'is_default' => true,
        ]);

        $institution = new Institution([
            'uuid' => (string) str()->uuid(),
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme-institute-live',
            'city' => 'Deoband',
            'state' => 'Uttar Pradesh',
            'country' => 'India',
            'status' => CatalogueStatus::Active->value,
        ]);
        $institution->tenant_id = $tenant->id;
        $institution->save();

        $fee1 = KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'CMS ED – IRME Institute Direct Programme Total Fee',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 2150000,
            'currency' => 'INR',
            'course_id' => null,
            'fee_code' => null,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);

        $fee2 = KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'CMS ED – University Partner Diploma Option Total Fee',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 7000000,
            'currency' => 'INR',
            'course_id' => null,
            'fee_code' => null,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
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

        for ($i = 1; $i <= 96; $i++) {
            KnowledgeItem::query()->create([
                'uuid' => (string) str()->uuid(),
                'tenant_id' => $tenant->id,
                'tenant_site_id' => $site->id,
                'type' => KnowledgeItemType::Faq->value,
                'title' => 'IRME FAQ '.$i,
                'draft_title' => 'IRME FAQ '.$i,
                'draft_body' => 'Answer body '.$i,
                'status' => KnowledgeItemStatus::Published->value,
                'published_at' => now(),
            ]);
        }

        $this->assertSame(0, Course::query()->where('tenant_id', $tenant->id)->where('course_code', 'CMS-ED')->count());

        return compact('tenant', 'site', 'institution', 'fee1', 'fee2', 'malformed');
    }

    public function test_production_like_dry_run_matches_existing_live_rows(): void
    {
        $seed = $this->seedProductionLikeTenant();
        $bundle = $this->productionLikeBundle();

        $report = $this->decodeReportAfter(function () use ($bundle): void {
            $this->dryRunBulkImport($bundle, 'irme001', 'IRME-MAIN');
        }, 'irme001');

        $tenantRes = $report['resolution']['tenant'] ?? [];
        $siteRes = $report['resolution']['site'] ?? [];

        $this->assertTrue($tenantRes['matched_existing_tenant'] ?? false);
        $this->assertSame('yes', $tenantRes['matched_existing'] ?? null);
        $this->assertTrue($siteRes['matched_existing_site'] ?? false);
        $this->assertSame('yes', $siteRes['matched_existing'] ?? null);
        $this->assertFalse($siteRes['created_from_bundle'] ?? true);
        $this->assertSame('normalized_domain', $siteRes['matched_by'] ?? null);
        $this->assertTrue($siteRes['site_code_backfill_proposed'] ?? false);

        $entries = collect($report['entries'] ?? []);

        $this->assertSame(0, $entries->where('entity', 'tenant_site')->where('action', 'insert')->count());
        $this->assertSame(1, $entries->where('entity', 'institution')->where('key', 'IRME-DEOBAND')->where('action', 'update')->count());
        $this->assertSame(0, $entries->where('entity', 'institution')->where('key', 'IRME-DEOBAND')->where('action', 'insert')->count());

        $feeUpdates = $entries->where('entity', 'knowledge_fee')->where('action', 'update');
        $this->assertSame(2, $feeUpdates->count());
        $this->assertSame(0, $entries->where('entity', 'knowledge_fee')->where('action', 'insert')->count());

        $this->assertTrue(
            $entries->contains(
                fn (array $e): bool => ($e['action'] ?? null) === 'legacy_warning'
                    && ($e['reason'] ?? null) === 'legacy_malformed_combined_alias',
            ),
        );

        $knowledgeInserts = $entries->where('entity', 'knowledge_item')->where('action', 'insert')->count();
        $knowledgeUpdates = $entries->where('entity', 'knowledge_item')->where('action', 'update')->count();
        $knowledgeSkips = $entries->where('file', 'knowledge_items_cleaned.csv')->where('action', 'skip')->count();
        $this->assertSame(0, $knowledgeInserts);
        $this->assertSame(96, $knowledgeUpdates + $knowledgeSkips);

        $this->assertSame(1, $entries->where('entity', 'course')->where('key', 'CMS-ED')->where('action', 'insert')->count());
        $this->assertSame(0, $report['errors'] ?? 1);
        $this->assertSame(0, $report['conflicts'] ?? 1);

        // Dry-run must not mutate live IDs.
        $this->assertNull($seed['fee1']->fresh()->course_id);
        $this->assertNull($seed['institution']->fresh()->institution_code);
        $this->assertSame([], $seed['site']->fresh()->metadata ?? []);
    }

    public function test_production_like_commit_then_second_import_is_idempotent(): void
    {
        $seed = $this->seedProductionLikeTenant();
        $bundle = $this->productionLikeBundle();
        $siteId = $seed['site']->id;
        $institutionId = $seed['institution']->id;
        $feeIds = [$seed['fee1']->id, $seed['fee2']->id];

        $this->withLocalEnvironment(function () use ($bundle): void {
            $this->commitBulkImport($bundle, 'irme001', 'IRME-MAIN');
            $this->commitBulkImport($bundle, 'irme001', 'IRME-MAIN');
        });

        $this->assertSame(1, TenantSite::query()->where('tenant_id', $seed['tenant']->id)->count());
        $site = TenantSite::query()->findOrFail($siteId);
        $this->assertSame('IRME-MAIN', $site->metadata['site_code'] ?? null);

        $institution = Institution::query()->findOrFail($institutionId);
        $this->assertSame('IRME-DEOBAND', $institution->institution_code);
        $this->assertSame(1, Institution::query()->where('tenant_id', $seed['tenant']->id)->where('city', 'Deoband')->count());

        $fees = KnowledgeFee::query()->where('tenant_id', $seed['tenant']->id)->orderBy('amount_minor')->get();
        $this->assertCount(2, $fees);
        $this->assertSame($feeIds, $fees->pluck('id')->all());
        $this->assertNotNull($fees[0]->course_id);
        $this->assertSame('CMS-ED-FEE-1', $fees[0]->fee_code);
        $this->assertSame('CMS-ED-FEE-2', $fees[1]->fee_code);

        $this->assertSame(1, Course::query()->where('tenant_id', $seed['tenant']->id)->where('course_code', 'CMS-ED')->count());
        $this->assertSame(96, KnowledgeItem::query()->where('tenant_id', $seed['tenant']->id)->count());

        $seed['malformed']->refresh();
        $this->assertSame(KnowledgeAlias::STATUS_ACTIVE, $seed['malformed']->status);
    }
}
