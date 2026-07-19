<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MySqlTenantSiteIntegritySchemaTest extends TestCase
{
    public function test_opt_in_isolated_mysql_schema_has_expected_composite_constraints(): void
    {
        if (env('TENANT_INTEGRITY_MYSQL_TEST') !== '1') {
            $this->markTestSkipped('Set TENANT_INTEGRITY_MYSQL_TEST=1 only for a pre-migrated isolated MySQL/MariaDB test database.');
        }

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $database = DB::connection()->getDatabaseName();
        $this->assertMatchesRegularExpression('/(?:test|testing)/i', $database);

        $expected = [
            'tenant_site_users' => 'tsu_tenant_site_fk',
            'widget_keys' => 'wk_tenant_site_fk',
            'widget_sessions' => 'ws_tenant_site_fk',
            'conversations' => 'conv_tenant_site_fk',
            'leads' => 'leads_tenant_site_fk',
            'knowledge_items' => 'ki_tenant_site_fk',
        ];

        foreach ($expected as $table => $constraint) {
            $columns = DB::table('information_schema.key_column_usage')
                ->where('constraint_schema', $database)
                ->where('table_name', $table)
                ->where('constraint_name', $constraint)
                ->orderBy('ordinal_position')
                ->get(['column_name', 'referenced_table_name', 'referenced_column_name']);

            $this->assertSame(['tenant_id', 'tenant_site_id'], $columns->pluck('column_name')->all());
            $this->assertSame(['tenant_sites', 'tenant_sites'], $columns->pluck('referenced_table_name')->all());
            $this->assertSame(['tenant_id', 'id'], $columns->pluck('referenced_column_name')->all());
        }

        $parentIndex = DB::table('information_schema.statistics')
            ->where('table_schema', $database)
            ->where('table_name', 'tenant_sites')
            ->where('index_name', 'tenant_sites_tenant_id_id_unique')
            ->orderBy('seq_in_index')
            ->get(['column_name', 'non_unique']);

        $this->assertSame(['tenant_id', 'id'], $parentIndex->pluck('column_name')->all());
        $this->assertSame([0, 0], $parentIndex->pluck('non_unique')->map(fn ($value): int => (int) $value)->all());
    }
}
