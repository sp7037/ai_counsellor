<?php

namespace Tests\Feature\BulkImport;

use App\Enums\Tenancy\TenantSiteStatus;
use App\Enums\Tenancy\TenantSiteType;
use App\Models\Tenant;
use App\Models\TenantSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BulkImport\Concerns\BuildsBulkImportBundles;
use Tests\TestCase;

/**
 * Site resolution: exact site_code, normalized-domain fallback, backfill, isolation.
 */
class SiteDomainMatchingTest extends TestCase
{
    use BuildsBulkImportBundles;
    use RefreshDatabase;

    private function irmeSitesBundle(string $domain = 'irme.in'): string
    {
        return $this->buildMinimalBundle([
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
IRME001,IRME INSTITUTE
CSV,
            'sites.csv' => <<<CSV
site_code,site_name,domain,tenant_code,status,default_site
IRME-MAIN,IRME Institute Main Website,{$domain},IRME001,active,yes
CSV,
        ]);
    }

    public function test_exact_site_code_match(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        $site = $tenant->sites()->create([
            'uuid' => (string) str()->uuid(),
            'name' => 'Live Widget Site',
            'type' => TenantSiteType::Website->value,
            'primary_domain' => 'other.example',
            'status' => TenantSiteStatus::Active->value,
            'metadata' => ['site_code' => 'IRME-MAIN'],
            'is_default' => true,
        ]);

        $report = $this->decodeReportAfter(function (): void {
            $this->dryRunBulkImport($this->irmeSitesBundle(), 'irme001', 'IRME-MAIN');
        }, 'irme001');

        $this->assertTrue($report['resolution']['site']['matched_existing_site'] ?? false);
        $this->assertSame('site_code', $report['resolution']['site']['matched_by'] ?? null);
        $this->assertSame($site->uuid, $report['resolution']['site']['site_uuid'] ?? null);
        $this->assertFalse(
            collect($report['entries'] ?? [])->contains(
                fn (array $e): bool => ($e['action'] ?? null) === 'insert' && ($e['entity'] ?? null) === 'tenant_site',
            ),
        );
    }

    public function test_blank_code_domain_fallback_and_backfill_proposed(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        $site = $tenant->sites()->create([
            'uuid' => (string) str()->uuid(),
            'name' => 'Live IRME Site',
            'type' => TenantSiteType::Website->value,
            'primary_domain' => 'irme.in',
            'status' => TenantSiteStatus::Active->value,
            'metadata' => [],
            'is_default' => true,
        ]);
        $siteId = $site->id;

        $report = $this->decodeReportAfter(function (): void {
            $this->dryRunBulkImport($this->irmeSitesBundle('https://www.irme.in/'), 'irme001', 'IRME-MAIN');
        }, 'irme001');

        $siteRes = $report['resolution']['site'] ?? [];
        $this->assertTrue($siteRes['matched_existing_site'] ?? false);
        $this->assertSame('yes', $siteRes['matched_existing'] ?? null);
        $this->assertFalse($siteRes['created_from_bundle'] ?? true);
        $this->assertSame('normalized_domain', $siteRes['matched_by'] ?? null);
        $this->assertSame('irme.in', $siteRes['normalized_existing_domain'] ?? null);
        $this->assertTrue($siteRes['site_code_backfill_proposed'] ?? false);
        $this->assertSame($site->uuid, $siteRes['site_uuid'] ?? null);
        $this->assertSame('Live IRME Site', $siteRes['site_display_name'] ?? null);

        $this->assertFalse(
            collect($report['entries'] ?? [])->contains(
                fn (array $e): bool => ($e['action'] ?? null) === 'insert' && ($e['entity'] ?? null) === 'tenant_site',
            ),
        );

        $this->withLocalEnvironment(function (): void {
            $this->commitBulkImport($this->irmeSitesBundle('https://www.irme.in/'), 'irme001', 'IRME-MAIN');
        });

        $site->refresh();
        $this->assertSame($siteId, $site->id);
        $this->assertSame('IRME-MAIN', $site->metadata['site_code'] ?? null);
        $this->assertSame(1, TenantSite::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_ambiguous_domain_is_rejected(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        foreach (['A', 'B'] as $suffix) {
            $tenant->sites()->create([
                'uuid' => (string) str()->uuid(),
                'name' => 'Site '.$suffix,
                'type' => TenantSiteType::Website->value,
                'primary_domain' => 'irme.in',
                'status' => TenantSiteStatus::Active->value,
                'metadata' => [],
                'is_default' => $suffix === 'A',
            ]);
        }

        $this->artisan('tenant:bulk-import', [
            'bundle' => $this->irmeSitesBundle(),
            '--tenant' => 'irme001',
            '--site' => 'IRME-MAIN',
        ])->assertFailed()
            ->expectsOutputToContain('Ambiguous site match');
    }

    public function test_cross_tenant_domain_is_not_matched(): void
    {
        $tenantA = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        $tenantB = Tenant::factory()->create([
            'name' => 'Other',
            'slug' => 'other001',
            'external_code' => 'OTHER001',
        ]);
        $tenantB->sites()->create([
            'uuid' => (string) str()->uuid(),
            'name' => 'Foreign IRME Domain',
            'type' => TenantSiteType::Website->value,
            'primary_domain' => 'irme.in',
            'status' => TenantSiteStatus::Active->value,
            'metadata' => [],
            'is_default' => true,
        ]);

        // Tenant A has no matching site — import should propose creating from bundle (dry-run insert).
        $report = $this->decodeReportAfter(function (): void {
            $this->dryRunBulkImport($this->irmeSitesBundle(), 'irme001', 'IRME-MAIN');
        }, 'irme001');

        $this->assertFalse($report['resolution']['site']['matched_existing_site'] ?? true);
        $this->assertTrue($report['resolution']['site']['created_from_bundle'] ?? false);
        $this->assertSame(0, $tenantA->sites()->count());
        $this->assertSame(1, $tenantB->sites()->where('primary_domain', 'irme.in')->count());
    }

    public function test_normalized_https_www_trailing_slash_matching(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        $tenant->sites()->create([
            'uuid' => (string) str()->uuid(),
            'name' => 'Live',
            'type' => TenantSiteType::Website->value,
            'primary_domain' => 'www.irme.in',
            'status' => TenantSiteStatus::Active->value,
            'metadata' => [],
            'is_default' => true,
        ]);

        $report = $this->decodeReportAfter(function (): void {
            $this->dryRunBulkImport($this->irmeSitesBundle('HTTPS://IRME.IN/'), 'irme001', 'IRME-MAIN');
        }, 'irme001');

        $this->assertTrue($report['resolution']['site']['matched_existing_site'] ?? false);
        $this->assertSame('normalized_domain', $report['resolution']['site']['matched_by'] ?? null);
        $this->assertSame('irme.in', $report['resolution']['site']['normalized_existing_domain'] ?? null);
    }
}
