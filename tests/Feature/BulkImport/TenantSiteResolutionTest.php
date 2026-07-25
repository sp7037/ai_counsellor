<?php

namespace Tests\Feature\BulkImport;

use App\Models\Tenant;
use App\Services\BulkImport\TenantSiteResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BulkImport\Concerns\BuildsBulkImportBundles;
use Tests\TestCase;

/**
 * Tenant and site resolution guards for production-safe bulk import.
 */
class TenantSiteResolutionTest extends TestCase
{
    use BuildsBulkImportBundles;
    use RefreshDatabase;

    public function test_existing_tenant_resolves_by_irme001_external_code(): void
    {
        $tenant = $this->createTenantByExternalCode('IRME001', ['name' => 'IRME Institute']);
        $this->createTenantSiteWithCode($tenant, 'IRME-MAIN', ['name' => 'IRME Institute Main Website']);

        $bundle = $this->buildMinimalBundle([
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
IRME001,IRME Institute
CSV,
            'sites.csv' => <<<'CSV'
site_code,site_name,domain,tenant_code,status
IRME-MAIN,IRME Institute Main Website,irme.example,IRME001,active
CSV,
        ]);

        $this->artisan('tenant:bulk-import', [
            'bundle' => $bundle,
            '--tenant' => 'IRME001',
            '--site' => 'IRME-MAIN',
        ])->assertSuccessful()
            ->expectsOutputToContain('matched_existing=yes');

        $this->assertSame(1, Tenant::query()->where('external_code', 'IRME001')->count());
    }

    public function test_missing_tenant_is_rejected_without_ensure_tenant(): void
    {
        $bundle = $this->buildMinimalBundle([
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
MISSING001,Missing Tenant
CSV,
            'sites.csv' => <<<'CSV'
site_code,site_name,domain,tenant_code,status
MISSING-MAIN,Missing Site,missing.example,MISSING001,active
CSV,
        ]);

        $countBefore = Tenant::query()->count();

        $this->artisan('tenant:bulk-import', [
            'bundle' => $bundle,
            '--tenant' => 'MISSING001',
            '--site' => 'MISSING-MAIN',
        ])->assertFailed()
            ->expectsOutputToContain('Unable to match tenant');

        $this->assertSame($countBefore, Tenant::query()->count());
    }

    public function test_ambiguous_tenant_match_is_rejected(): void
    {
        Tenant::factory()->create(['name' => 'Duplicate Name Tenant', 'external_code' => 'DUP-A']);
        Tenant::factory()->create(['name' => 'Duplicate Name Tenant', 'external_code' => 'DUP-B']);

        $bundle = $this->buildMinimalBundle([
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
DUP-A,Duplicate Name Tenant
CSV,
            'sites.csv' => <<<'CSV'
site_code,site_name,domain,tenant_code,status
DUP-MAIN,Duplicate Site,dup.example,DUP-A,active
CSV,
        ]);

        $this->createTenantSiteWithCode(
            Tenant::query()->where('external_code', 'DUP-A')->firstOrFail(),
            'DUP-MAIN',
        );

        $this->artisan('tenant:bulk-import', [
            'bundle' => $bundle,
            '--tenant' => 'Duplicate Name Tenant',
            '--site' => 'DUP-MAIN',
        ])->assertFailed()
            ->expectsOutputToContain('Ambiguous tenant match');
    }

    public function test_site_belonging_to_other_tenant_is_not_used(): void
    {
        $tenantA = $this->createTenantByExternalCode('TENANT-A', ['name' => 'Tenant A']);
        $tenantB = $this->createTenantByExternalCode('TENANT-B', ['name' => 'Tenant B']);
        $siteB = $this->createTenantSiteWithCode($tenantB, 'SHARED-SITE', ['name' => 'Shared Site Name']);

        $resolver = app(TenantSiteResolver::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('was not found for the resolved tenant');

        try {
            $resolver->resolveSite($tenantA, 'SHARED-SITE', []);
        } finally {
            $siteB->refresh();
            $this->assertSame($tenantB->id, $siteB->tenant_id);
            $this->assertSame(0, $tenantA->sites()->where('metadata->site_code', 'SHARED-SITE')->count());
        }
    }

    public function test_ensure_tenant_is_rejected_when_app_env_is_production(): void
    {
        $bundle = $this->buildMinimalBundle([
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
PROD001,Production Tenant
CSV,
            'sites.csv' => <<<'CSV'
site_code,site_name,domain,tenant_code,status
PROD-MAIN,Production Site,prod.example,PROD001,active
CSV,
        ]);

        $this->withProductionEnvironment(function () use ($bundle): void {
            $this->artisan('tenant:bulk-import', [
                'bundle' => $bundle,
                '--tenant' => 'PROD001',
                '--site' => 'PROD-MAIN',
                '--commit' => true,
                '--confirmation' => 'PROD001',
                '--ensure-tenant' => true,
            ])->assertFailed()
                ->expectsOutputToContain('--ensure-tenant is allowed only when APP_ENV=local or testing');
        });

        $this->assertNull(Tenant::query()->where('external_code', 'PROD001')->first());
    }

    public function test_no_tenant_creation_without_ensure_tenant_flag(): void
    {
        $bundle = $this->buildMinimalBundle([
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
NEW001,Brand New Tenant
CSV,
            'sites.csv' => <<<'CSV'
site_code,site_name,domain,tenant_code,status
NEW-MAIN,Brand New Site,new.example,NEW001,active
CSV,
        ]);

        $this->withLocalEnvironment(function () use ($bundle): void {
            $this->artisan('tenant:bulk-import', [
                'bundle' => $bundle,
                '--tenant' => 'NEW001',
                '--site' => 'NEW-MAIN',
                '--commit' => true,
                '--confirmation' => 'NEW001',
            ])->assertFailed();
        });

        $this->assertNull(Tenant::query()->where('external_code', 'NEW001')->first());
    }
}
