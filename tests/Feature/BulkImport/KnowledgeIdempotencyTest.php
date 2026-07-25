<?php

namespace Tests\Feature\BulkImport;

use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Models\KnowledgeItem;
use App\Models\KnowledgeVersion;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BulkImport\Concerns\BuildsBulkImportBundles;
use Tests\TestCase;

/**
 * Knowledge item bulk import preserves UUIDs and is idempotent on re-import.
 */
class KnowledgeIdempotencyTest extends TestCase
{
    use BuildsBulkImportBundles;
    use RefreshDatabase;

    private function knowledgeBundle(): string
    {
        return $this->buildMinimalBundle([
            'knowledge_items_cleaned.csv' => <<<'CSV'
uuid,type,title,body_clean,status
11111111-1111-4111-8111-111111111101,faq,CMS ED overview,Overview body for CMS ED.,published
11111111-1111-4111-8111-111111111102,faq,CMS ED admission steps,Apply online with registration.,published
11111111-1111-4111-8111-111111111103,policy,CMS ED refund policy,Refunds follow institute policy.,draft
CSV,
        ]);
    }

    public function test_first_commit_creates_items_with_versions_and_current_version_id(): void
    {
        $this->createTenantByExternalCode('TEST001');
        $this->createTenantSiteWithCode(
            Tenant::query()->where('external_code', 'TEST001')->firstOrFail(),
            'TEST-MAIN',
        );

        $bundle = $this->knowledgeBundle();

        $this->withLocalEnvironment(function () use ($bundle): void {
            $this->commitBulkImport($bundle, 'TEST001', 'TEST-MAIN');
        });

        $tenant = Tenant::query()->where('external_code', 'TEST001')->firstOrFail();
        $items = KnowledgeItem::query()->where('tenant_id', $tenant->id)->orderBy('uuid')->get();

        $this->assertCount(3, $items);

        $published = $items->filter(fn (KnowledgeItem $item) => $item->status === KnowledgeItemStatus::Published);
        $this->assertCount(2, $published);

        foreach ($published as $item) {
            $this->assertNotNull($item->current_version_id);
            $this->assertTrue(
                KnowledgeVersion::query()->whereKey($item->current_version_id)->exists(),
            );
        }
    }

    public function test_second_commit_import_is_idempotent_without_new_rows(): void
    {
        $this->createTenantByExternalCode('TEST001');
        $this->createTenantSiteWithCode(
            Tenant::query()->where('external_code', 'TEST001')->firstOrFail(),
            'TEST-MAIN',
        );

        $bundle = $this->knowledgeBundle();

        $this->withLocalEnvironment(function () use ($bundle): void {
            $this->commitBulkImport($bundle, 'TEST001', 'TEST-MAIN');
        });

        $tenant = Tenant::query()->where('external_code', 'TEST001')->firstOrFail();
        $countAfterFirst = KnowledgeItem::query()->where('tenant_id', $tenant->id)->count();
        $uuidsAfterFirst = KnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('uuid')
            ->pluck('uuid')
            ->all();

        $report = $this->decodeReportAfter(function () use ($bundle): void {
            $this->withLocalEnvironment(function () use ($bundle): void {
                $this->commitBulkImport($bundle, 'TEST001', 'TEST-MAIN');
            });
        }, 'TEST001');

        $items = KnowledgeItem::query()->where('tenant_id', $tenant->id)->orderBy('uuid')->get();

        $this->assertSame($countAfterFirst, $items->count());
        $this->assertSame($uuidsAfterFirst, $items->pluck('uuid')->all());

        $expectedUuids = [
            '11111111-1111-4111-8111-111111111101',
            '11111111-1111-4111-8111-111111111102',
            '11111111-1111-4111-8111-111111111103',
        ];

        $this->assertSame($expectedUuids, $items->pluck('uuid')->sort()->values()->all());

        foreach ($items->where('status', KnowledgeItemStatus::Published) as $item) {
            $this->assertNotNull($item->current_version_id);
        }

        $knowledgeInserts = collect($report['entries'] ?? [])
            ->where('action', 'insert')
            ->where('entity', 'knowledge_item')
            ->count();

        $this->assertSame(0, $knowledgeInserts, 'Second import should not insert new knowledge items.');
        $knowledgeActions = collect($report['entries'] ?? [])
            ->filter(fn (array $entry): bool => ($entry['file'] ?? '') === 'knowledge_items_cleaned.csv')
            ->pluck('action')
            ->unique()
            ->values();

        $this->assertTrue(
            $knowledgeActions->contains('skip') || $knowledgeActions->contains('update'),
            'Second import should skip or update existing knowledge items.',
        );
    }
}
