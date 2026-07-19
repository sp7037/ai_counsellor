<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantIntegrityAuditCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertIsolatedSqliteTestDatabase();
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
    }

    public function test_valid_and_intentional_tenant_global_rows_pass_without_mutation(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant();
        $itemId = DB::table('knowledge_items')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'tenant_site_id' => null,
            'type' => 'faq',
            'status' => 'draft',
            'locale' => 'en',
            'title' => 'Tenant-global audit fixture',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $before = (array) DB::table('knowledge_items')->find($itemId);

        $exitCode = Artisan::call('tenant-integrity:audit', ['--json' => true]);
        $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode);
        $this->assertTrue($result['read_only']);
        $this->assertSame(0, $result['blocking_violations']);
        $this->assertSame($before, (array) DB::table('knowledge_items')->find($itemId));
    }

    public function test_audit_reports_mismatches_orphans_and_invalid_nulls_without_sensitive_content_or_mutation(): void
    {
        ['tenant' => $tenantA, 'key' => $keyA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB, 'key' => $keyB] = $this->createWidgetReadyTenant();
        $siteA = $tenantA->sites()->where('is_default', true)->firstOrFail();
        $siteB = $tenantB->sites()->where('is_default', true)->firstOrFail();
        $missingSiteId = 999999999;
        $sensitiveTitle = 'PRIVATE_KNOWLEDGE_TITLE_MUST_NOT_APPEAR';
        $sensitiveBody = 'PRIVATE_KNOWLEDGE_BODY_MUST_NOT_APPEAR';
        $knowledgeId = DB::table('knowledge_items')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantA->id,
            'tenant_site_id' => $siteA->id,
            'type' => 'faq',
            'status' => 'draft',
            'locale' => 'en',
            'title' => $sensitiveTitle,
            'draft_body' => $sensitiveBody,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $accessLogId = DB::table('tenant_site_access_logs')->insertGetId([
            'tenant_id' => null,
            'tenant_site_id' => $siteA->id,
            'action' => 'blocked',
            'reason' => 'PRIVATE_REASON_MUST_NOT_APPEAR',
            'created_at' => now(),
        ]);

        Schema::disableForeignKeyConstraints();
        DB::table('widget_keys')->where('id', $keyA->id)->update(['tenant_site_id' => $siteB->id]);
        DB::table('widget_keys')->where('id', $keyB->id)->update(['tenant_site_id' => $missingSiteId]);
        DB::table('knowledge_items')->where('id', $knowledgeId)->update(['tenant_site_id' => $siteB->id]);
        Schema::enableForeignKeyConstraints();

        $before = [
            'key_a' => (array) DB::table('widget_keys')->find($keyA->id),
            'key_b' => (array) DB::table('widget_keys')->find($keyB->id),
            'knowledge' => (array) DB::table('knowledge_items')->find($knowledgeId),
            'access_log' => (array) DB::table('tenant_site_access_logs')->find($accessLogId),
        ];

        try {
            $exitCode = Artisan::call('tenant-integrity:audit', ['--json' => true, '--limit' => 10]);
            $output = Artisan::output();
            $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            $types = collect($result['tables'])
                ->flatMap(fn (array $table): array => array_column($table['violations'], 'type'))
                ->all();

            $this->assertSame(1, $exitCode);
            $this->assertGreaterThanOrEqual(4, $result['blocking_violations']);
            $this->assertContains('tenant_site_mismatch', $types);
            $this->assertContains('site_missing', $types);
            $this->assertContains('tenant_missing_for_site', $types);
            $this->assertStringNotContainsString($sensitiveTitle, $output);
            $this->assertStringNotContainsString($sensitiveBody, $output);
            $this->assertStringNotContainsString('PRIVATE_REASON_MUST_NOT_APPEAR', $output);
            $this->assertSame($before['key_a'], (array) DB::table('widget_keys')->find($keyA->id));
            $this->assertSame($before['key_b'], (array) DB::table('widget_keys')->find($keyB->id));
            $this->assertSame($before['knowledge'], (array) DB::table('knowledge_items')->find($knowledgeId));
            $this->assertSame($before['access_log'], (array) DB::table('tenant_site_access_logs')->find($accessLogId));
        } finally {
            Schema::disableForeignKeyConstraints();
            DB::table('widget_keys')->where('id', $keyA->id)->update(['tenant_site_id' => $siteA->id]);
            DB::table('widget_keys')->where('id', $keyB->id)->update(['tenant_site_id' => $siteB->id]);
            DB::table('knowledge_items')->where('id', $knowledgeId)->update(['tenant_site_id' => $siteA->id]);
            DB::table('tenant_site_access_logs')->where('id', $accessLogId)->delete();
            Schema::enableForeignKeyConstraints();
        }
    }

    public function test_human_output_is_concise_and_invalid_limits_are_rejected(): void
    {
        $this->createWidgetReadyTenant();

        $this->assertSame(0, Artisan::call('tenant-integrity:audit', ['--limit' => 0]));
        $output = Artisan::output();
        $this->assertStringContainsString('READ-ONLY', $output);
        $this->assertStringContainsString('blocking=0', $output);
        $this->assertSame(2, Artisan::call('tenant-integrity:audit', ['--limit' => 1001]));
    }

    private function assertIsolatedSqliteTestDatabase(): void
    {
        if (
            app()->environment() !== 'testing'
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException('P1 audit tests require the isolated SQLite :memory: test database.');
        }
    }
}
