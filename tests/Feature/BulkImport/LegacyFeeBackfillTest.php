<?php

namespace Tests\Feature\BulkImport;

use App\Enums\Knowledge\KnowledgeFeeType;
use App\Enums\Knowledge\KnowledgePublishableStatus;
use App\Models\Course;
use App\Models\KnowledgeFee;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BulkImport\Concerns\BuildsBulkImportBundles;
use Tests\TestCase;

/**
 * Legacy unlinked KnowledgeFee rows are backfilled by fee import without creating duplicates.
 */
class LegacyFeeBackfillTest extends TestCase
{
    use BuildsBulkImportBundles;
    use RefreshDatabase;

    private function legacyFeeBackfillBundle(): string
    {
        return $this->buildMinimalBundle([
            'fees.csv' => <<<'CSV'
course_code,fee_code,variant_label,currency,amount_minor_units,status
CMS-ED,CMS-ED-DIRECT,IRME Institute Direct Programme,INR,2150000,published
CMS-ED,CMS-ED-DIPLOMA,University Partner Diploma Option,INR,7000000,published
CSV,
        ]);
    }

    /**
     * @return array{tenant: Tenant, directFee: KnowledgeFee, diplomaFee: KnowledgeFee}
     */
    private function seedLegacyUnlinkedFees(): array
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant([
            'external_code' => 'TEST001',
            'name' => 'Legacy Fee Tenant',
        ]);

        $directFee = KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'CMS ED – IRME Institute Direct Programme Total Fee',
            'variant_label' => null,
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 2150000,
            'currency' => 'INR',
            'course_id' => null,
            'fee_code' => null,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);

        $diplomaFee = KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'CMS ED – University Partner Diploma Option Total Fee',
            'variant_label' => null,
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 7000000,
            'currency' => 'INR',
            'course_id' => null,
            'fee_code' => null,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);

        $this->createTenantSiteWithCode($tenant, 'TEST-MAIN');

        return compact('tenant', 'directFee', 'diplomaFee');
    }

    public function test_dry_run_reports_legacy_fee_backfill_as_update_not_insert(): void
    {
        ['tenant' => $tenant, 'directFee' => $directFee, 'diplomaFee' => $diplomaFee] = $this->seedLegacyUnlinkedFees();

        $report = $this->decodeReportAfter(function (): void {
            $this->dryRunBulkImport($this->legacyFeeBackfillBundle(), 'TEST001', 'TEST-MAIN');
        }, 'TEST001');

        $feeEntries = collect($report['entries'] ?? [])->where('entity', 'knowledge_fee');
        $this->assertSame(2, $feeEntries->where('action', 'update')->count());
        $this->assertSame(0, $feeEntries->where('action', 'insert')->count());
        $this->assertSame(2, KnowledgeFee::query()->where('tenant_id', $tenant->id)->count());
        $this->assertNull($directFee->fresh()->course_id);
        $this->assertNull($diplomaFee->fresh()->course_id);
    }

    public function test_same_amount_for_another_course_is_not_matched(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant([
            'external_code' => 'TEST001',
            'name' => 'Other Course Fee Tenant',
        ]);
        $this->createTenantSiteWithCode($tenant, 'TEST-MAIN');

        $otherCourse = new Course([
            'uuid' => (string) str()->uuid(),
            'name' => 'Other Course',
            'slug' => 'other-course',
            'course_code' => 'OTHER-1',
            'status' => \App\Enums\Configuration\CatalogueStatus::Active->value,
        ]);
        $otherCourse->tenant_id = $tenant->id;
        $otherCourse->save();

        KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'Other Course Fee',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 2150000,
            'currency' => 'INR',
            'course_id' => $otherCourse->id,
            'fee_code' => null,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);

        $this->withLocalEnvironment(function (): void {
            $this->commitBulkImport($this->legacyFeeBackfillBundle(), 'TEST001', 'TEST-MAIN');
        });

        $otherFee = KnowledgeFee::query()->where('tenant_id', $tenant->id)->where('course_id', $otherCourse->id)->firstOrFail();
        $this->assertNull($otherFee->fee_code);
        $this->assertSame($otherCourse->id, $otherFee->course_id);

        $cmsFees = KnowledgeFee::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('fee_code')
            ->count();
        $this->assertSame(2, $cmsFees);
    }

    public function test_fee_import_backfills_course_id_and_fee_code_preserving_ids(): void
    {
        ['tenant' => $tenant, 'directFee' => $directFee, 'diplomaFee' => $diplomaFee] = $this->seedLegacyUnlinkedFees();
        $directId = $directFee->id;
        $diplomaId = $diplomaFee->id;

        $this->withLocalEnvironment(function (): void {
            $this->commitBulkImport($this->legacyFeeBackfillBundle(), 'TEST001', 'TEST-MAIN');
        });

        $cmsCourse = Course::query()
            ->where('tenant_id', $tenant->id)
            ->where('course_code', 'CMS-ED')
            ->firstOrFail();

        $fees = KnowledgeFee::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('amount_minor')
            ->get();

        $this->assertCount(2, $fees);
        $this->assertSame([$directId, $diplomaId], $fees->pluck('id')->all());

        foreach ($fees as $fee) {
            $this->assertSame($cmsCourse->id, $fee->course_id);
            $this->assertNotNull($fee->fee_code);
            $this->assertSame(KnowledgePublishableStatus::Published, $fee->status);
        }

        $this->assertSame('CMS-ED-DIRECT', $fees[0]->fee_code);
        $this->assertSame('CMS-ED-DIPLOMA', $fees[1]->fee_code);
    }

    public function test_ambiguous_same_amount_unlinked_fees_without_variant_match_records_conflict(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant([
            'external_code' => 'TEST001',
            'name' => 'Ambiguous Fee Tenant',
        ]);

        KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'Legacy option alpha total fee',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 2150000,
            'currency' => 'INR',
            'course_id' => null,
            'fee_code' => null,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);

        KnowledgeFee::query()->create([
            'tenant_id' => $tenant->id,
            'label' => 'Legacy option beta total fee',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 2150000,
            'currency' => 'INR',
            'course_id' => null,
            'fee_code' => null,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);

        $this->createTenantSiteWithCode($tenant, 'TEST-MAIN');

        $report = $this->decodeReportAfter(function (): void {
            $this->withLocalEnvironment(function (): void {
                $this->artisan('tenant:bulk-import', [
                    'bundle' => $this->legacyFeeBackfillBundle(),
                    '--tenant' => 'TEST001',
                    '--site' => 'TEST-MAIN',
                    '--commit' => true,
                    '--confirmation' => 'TEST001',
                ])->assertFailed();
            });
        }, 'TEST001');

        $messages = collect($report['entries'] ?? [])->pluck('message')->filter()->implode(' ');

        $this->assertGreaterThan(0, $report['conflicts'] ?? 0);
        $this->assertStringContainsString('Ambiguous', $messages);
    }

    public function test_cross_tenant_fee_is_never_matched(): void
    {
        ['tenant' => $tenantA, 'directFee' => $feeA] = $this->seedLegacyUnlinkedFees();
        ['tenant' => $tenantB] = $this->createWidgetReadyTenant([
            'external_code' => 'OTHER001',
            'name' => 'Other Tenant',
        ]);

        $foreignFee = KnowledgeFee::query()->create([
            'tenant_id' => $tenantB->id,
            'label' => 'CMS ED – IRME Institute Direct Programme Total Fee',
            'fee_type' => KnowledgeFeeType::Exact->value,
            'amount_minor' => 2150000,
            'currency' => 'INR',
            'course_id' => null,
            'fee_code' => null,
            'status' => KnowledgePublishableStatus::Published->value,
            'published_at' => now(),
        ]);

        $this->withLocalEnvironment(function (): void {
            $this->commitBulkImport($this->legacyFeeBackfillBundle(), 'TEST001', 'TEST-MAIN');
        });

        $foreignFee->refresh();
        $this->assertNull($foreignFee->course_id);
        $this->assertNull($foreignFee->fee_code);

        $linked = KnowledgeFee::query()->whereKey($feeA->id)->firstOrFail();
        $this->assertSame($tenantA->id, $linked->tenant_id);
        $this->assertNotNull($linked->course_id);
    }

    public function test_repeat_fee_import_is_idempotent(): void
    {
        ['tenant' => $tenant, 'directFee' => $directFee, 'diplomaFee' => $diplomaFee] = $this->seedLegacyUnlinkedFees();
        $expectedIds = [$directFee->id, $diplomaFee->id];
        $bundle = $this->legacyFeeBackfillBundle();

        $this->withLocalEnvironment(function () use ($bundle): void {
            $this->commitBulkImport($bundle, 'TEST001', 'TEST-MAIN');
            $this->commitBulkImport($bundle, 'TEST001', 'TEST-MAIN');
        });

        $fees = KnowledgeFee::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('amount_minor')
            ->get();

        $this->assertCount(2, $fees);
        $this->assertSame($expectedIds, $fees->pluck('id')->all());
    }
}
