<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantSiteDatabaseIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_tenant_site_insert_succeeds_at_database_layer(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant();
        $site = $tenant->sites()->where('is_default', true)->firstOrFail();

        $id = $this->insertWidgetKey($tenant->id, $site->id, 'same-tenant');

        $this->assertDatabaseHas('widget_keys', [
            'id' => $id,
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $site->id,
        ]);
    }

    public function test_cross_tenant_site_insert_fails_at_database_layer(): void
    {
        ['tenant' => $tenantA] = $this->createWidgetReadyTenant();
        ['tenant' => $tenantB] = $this->createWidgetReadyTenant();
        $siteB = $tenantB->sites()->where('is_default', true)->firstOrFail();

        $this->expectException(QueryException::class);
        $this->insertWidgetKey($tenantA->id, $siteB->id, 'cross-tenant');
    }

    public function test_intentional_tenant_global_null_site_insert_succeeds(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant();

        $id = DB::table('knowledge_items')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'tenant_site_id' => null,
            'type' => 'faq',
            'status' => 'draft',
            'locale' => 'en',
            'title' => 'Tenant-global knowledge',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('knowledge_items', ['id' => $id, 'tenant_site_id' => null]);
    }

    public function test_orphan_site_reference_fails_at_database_layer(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant();

        $this->expectException(QueryException::class);
        $this->insertWidgetKey($tenant->id, 999999999, 'orphan-site');
    }

    public function test_non_null_site_cannot_bypass_required_tenant(): void
    {
        ['tenant' => $tenant] = $this->createWidgetReadyTenant();
        $site = $tenant->sites()->where('is_default', true)->firstOrFail();

        $this->expectException(QueryException::class);
        $this->insertWidgetKey(null, $site->id, 'null-tenant');
    }

    public function test_required_site_user_relationship_rejects_null_site(): void
    {
        ['tenant' => $tenant, 'user' => $user] = $this->createWidgetReadyTenant();

        $this->expectException(QueryException::class);
        DB::table('tenant_site_users')->insert([
            'tenant_id' => $tenant->id,
            'tenant_site_id' => null,
            'user_id' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertWidgetKey(?int $tenantId, ?int $siteId, string $suffix): int
    {
        return DB::table('widget_keys')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'tenant_site_id' => $siteId,
            'public_key' => 'wk_db_integrity_'.$suffix.'_'.Str::random(12),
            'name' => 'Database integrity fixture',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
