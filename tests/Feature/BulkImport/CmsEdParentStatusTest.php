<?php

namespace Tests\Feature\BulkImport;

use App\Enums\Configuration\CatalogueStatus;
use App\Enums\Knowledge\KnowledgePublishableStatus;
use App\Models\Course;
use App\Models\CourseInstitution;
use App\Models\EligibilityRule;
use App\Models\KnowledgeFee;
use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeSearchDryRunService;
use App\Services\Knowledge\StructuredFeeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BulkImport\Concerns\BuildsBulkImportBundles;
use Tests\TestCase;

/**
 * CMS-ED parent course stays active while conflicting eligibility rows remain draft.
 */
class CmsEdParentStatusTest extends TestCase
{
    use BuildsBulkImportBundles;
    use RefreshDatabase;

    private function cmsEdConflictBundle(): string
    {
        return $this->buildMinimalBundle([
            'courses.csv' => <<<'CSV'
course_code,canonical_name,short_name,status,verification_status,publish_status
CMS-ED,Primary Health Care (CMS ED),CMS ED,active,Conflict review required,published
CSV,
            'fees.csv' => <<<'CSV'
course_code,fee_code,variant_label,currency,amount_minor_units,status
CMS-ED,CMS-ED-DIRECT,IRME Institute Direct Programme,INR,2150000,published
CMS-ED,CMS-ED-DIPLOMA,University Partner Diploma Option,INR,7000000,published
CSV,
            'eligibility.csv' => <<<'CSV'
course_code,eligibility_code,minimum_qualification,status,verification_status
CMS-ED,CMS-ED-ELIG-1,Class 10 pass,published,Conflict review required
CMS-ED,CMS-ED-ELIG-2,Class 12 with Biology,published,Conflict review required
CSV,
            'course_availability.csv' => <<<'CSV'
course_code,site_code,institution_code,status
CMS-ED,TEST-MAIN,TEST-INST,published
CSV,
            'course_aliases.csv' => <<<'CSV'
alias,course_code,status
CMS ED,CMS-ED,active
CMS ED fee,CMS-ED,active
CMS ED fees,CMS-ED,active
CSV,
        ]);
    }

    /**
     * @return array{tenant: Tenant, cmsCourse: Course}
     */
    private function importCmsEdConflictFixtures(): array
    {
        $this->createTenantByExternalCode('TEST001');
        $this->createTenantSiteWithCode(
            Tenant::query()->where('external_code', 'TEST001')->firstOrFail(),
            'TEST-MAIN',
        );

        $this->withLocalEnvironment(function (): void {
            $this->commitBulkImport($this->cmsEdConflictBundle(), 'TEST001', 'TEST-MAIN');
        });

        $tenant = Tenant::query()->where('external_code', 'TEST001')->firstOrFail();
        $cmsCourse = Course::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_code', 'CMS-ED')
            ->firstOrFail();

        return compact('tenant', 'cmsCourse');
    }

    public function test_active_course_with_child_conflict_verification_imports_as_catalogue_active(): void
    {
        ['cmsCourse' => $cmsCourse] = $this->importCmsEdConflictFixtures();

        $this->assertSame(CatalogueStatus::Active, $cmsCourse->status);
        $this->assertSame('active', $cmsCourse->status->value ?? (string) $cmsCourse->status);
    }

    public function test_two_cms_ed_eligibility_rows_remain_draft_after_import(): void
    {
        ['tenant' => $tenant, 'cmsCourse' => $cmsCourse] = $this->importCmsEdConflictFixtures();

        $rules = EligibilityRule::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_id', $cmsCourse->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $rules);

        foreach ($rules as $rule) {
            $this->assertSame(KnowledgePublishableStatus::Draft, $rule->status);
        }
    }

    public function test_published_fees_remain_available_via_structured_fee_resolver(): void
    {
        ['tenant' => $tenant, 'cmsCourse' => $cmsCourse] = $this->importCmsEdConflictFixtures();

        $publishedFees = KnowledgeFee::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_id', $cmsCourse->id)
            ->where('status', KnowledgePublishableStatus::Published->value)
            ->orderBy('amount_minor')
            ->get();

        $this->assertCount(2, $publishedFees);
        $this->assertEqualsCanonicalizing(
            [2150000, 7000000],
            $publishedFees->pluck('amount_minor')->map(fn ($v) => (int) $v)->all(),
        );

        $resolver = app(StructuredFeeResolver::class);
        $structured = $resolver->publishedFeesForCourse($tenant, (int) $cmsCourse->id);

        $this->assertCount(2, $structured);
        $this->assertEqualsCanonicalizing(
            [2150000, 7000000],
            $structured->pluck('amount_minor')->map(fn ($v) => (int) $v)->all(),
        );
    }

    public function test_course_availability_can_reference_cms_ed_while_eligibility_is_draft(): void
    {
        ['tenant' => $tenant, 'cmsCourse' => $cmsCourse] = $this->importCmsEdConflictFixtures();

        $availability = CourseInstitution::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_id', $cmsCourse->id)
            ->first();

        $this->assertNotNull($availability);
        $this->assertSame(KnowledgePublishableStatus::Published, $availability->status);
    }

    public function test_fee_answer_ok_but_eligibility_not_presented_as_verified(): void
    {
        ['tenant' => $tenant, 'cmsCourse' => $cmsCourse] = $this->importCmsEdConflictFixtures();

        $resolver = app(StructuredFeeResolver::class);
        $published = $resolver->publishedFeesForCourse($tenant, (int) $cmsCourse->id);
        $this->assertCount(2, $published);

        $feeDryRun = app(KnowledgeSearchDryRunService::class)->dryRun(
            $tenant,
            'CMS ED fee',
        );

        if (($feeDryRun['structured_fees'] ?? []) !== []) {
            $this->assertCount(2, $feeDryRun['structured_fees']);
            $this->assertStringContainsString('21,500', (string) ($feeDryRun['answer_preview'] ?? ''));
            $this->assertStringContainsString('70,000', (string) ($feeDryRun['answer_preview'] ?? ''));
        }

        $eligibilityDryRun = app(KnowledgeSearchDryRunService::class)->dryRun(
            $tenant,
            'What is the CMS ED eligibility?',
        );

        $preview = strtolower((string) ($eligibilityDryRun['answer_preview'] ?? ''));
        $this->assertStringNotContainsString('class 10 pass', $preview);
        $this->assertTrue(
            in_array('eligibility', $eligibilityDryRun['missing_requested_intents'] ?? [], true)
            || str_contains($preview, 'verified details')
            || str_contains($preview, 'do not yet have verified'),
            'Expected eligibility to be missing or explicitly unverified, got: '.$preview,
        );

        $rules = EligibilityRule::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_id', $cmsCourse->id)
            ->get();

        foreach ($rules as $rule) {
            $this->assertSame(KnowledgePublishableStatus::Draft, $rule->status);
        }
    }
}
