<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class TenantSiteIntegrityMigrationTest extends TestCase
{
    private const MIGRATION = '2026_07_19_000001_enforce_tenant_site_integrity.php';

    protected function setUp(): void
    {
        parent::setUp();

        if (
            app()->environment() !== 'testing'
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new RuntimeException('P1 migration tests require the isolated SQLite :memory: test database.');
        }

        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
    }

    public function test_fresh_test_database_has_parent_index_and_all_composite_foreign_keys(): void
    {
        $this->assertTrue($this->hasUniqueIndex('tenant_sites', ['tenant_id', 'id']));

        foreach ($this->constraintTables() as $table) {
            $this->assertTrue(
                $this->hasCompositeForeignKey($table),
                'Expected tenant/site composite foreign key on '.$table,
            );
        }
    }

    public function test_rollback_removes_children_before_parent_and_reapplication_succeeds(): void
    {
        $migration = require database_path('migrations/'.self::MIGRATION);

        $migration->down();

        $this->assertFalse($this->hasUniqueIndex('tenant_sites', ['tenant_id', 'id']));
        foreach ($this->constraintTables() as $table) {
            $this->assertFalse($this->hasCompositeForeignKey($table));
            $this->assertTrue($this->hasSingleSiteForeignKey($table));
        }

        $migration->up();

        $this->assertTrue($this->hasUniqueIndex('tenant_sites', ['tenant_id', 'id']));
        foreach ($this->constraintTables() as $table) {
            $this->assertTrue($this->hasCompositeForeignKey($table));
        }
    }

    public function test_migration_guard_aborts_before_ddl_when_legacy_mismatch_exists(): void
    {
        ['tenant' => $tenantA, 'key' => $keyA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB] = $this->createWidgetReadyTenant();
        $siteA = $tenantA->sites()->where('is_default', true)->firstOrFail();
        $siteB = $tenantB->sites()->where('is_default', true)->firstOrFail();
        $migration = require database_path('migrations/'.self::MIGRATION);

        $migration->down();
        DB::table('widget_keys')->where('id', $keyA->id)->update(['tenant_site_id' => $siteB->id]);

        try {
            $migration->up();
            $this->fail('Expected the migration guard to reject the legacy mismatch.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('aborted before schema changes', $exception->getMessage());
            $this->assertStringContainsString('widget_keys:tenant_site_mismatch=1', $exception->getMessage());
            $this->assertFalse($this->hasUniqueIndex('tenant_sites', ['tenant_id', 'id']));
            $this->assertTrue($this->hasSingleSiteForeignKey('widget_keys'));
        } finally {
            DB::table('widget_keys')->where('id', $keyA->id)->update(['tenant_site_id' => $siteA->id]);
            $migration->up();
        }
    }

    /** @return list<string> */
    private function constraintTables(): array
    {
        return [
            'tenant_site_users',
            'widget_keys',
            'widget_sessions',
            'conversations',
            'leads',
            'knowledge_items',
        ];
    }

    /** @param list<string> $columns */
    private function hasUniqueIndex(string $table, array $columns): bool
    {
        return collect(Schema::getIndexes($table))->contains(
            fn (array $index): bool => ($index['unique'] ?? false)
                && array_values($index['columns'] ?? []) === $columns,
        );
    }

    private function hasCompositeForeignKey(string $table): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(
            fn (array $foreign): bool => array_values($foreign['columns'] ?? []) === ['tenant_id', 'tenant_site_id']
                && ($foreign['foreign_table'] ?? null) === 'tenant_sites'
                && array_values($foreign['foreign_columns'] ?? []) === ['tenant_id', 'id'],
        );
    }

    private function hasSingleSiteForeignKey(string $table): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(
            fn (array $foreign): bool => array_values($foreign['columns'] ?? []) === ['tenant_site_id']
                && ($foreign['foreign_table'] ?? null) === 'tenant_sites'
                && array_values($foreign['foreign_columns'] ?? []) === ['id'],
        );
    }
}
