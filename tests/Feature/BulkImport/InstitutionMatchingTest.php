<?php

namespace Tests\Feature\BulkImport;

use App\Enums\Configuration\CatalogueStatus;
use App\Models\Institution;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\BulkImport\Concerns\BuildsBulkImportBundles;
use Tests\TestCase;

/**
 * Institution resolution: code, name+city fallback, backfill, isolation, material conflict.
 */
class InstitutionMatchingTest extends TestCase
{
    use BuildsBulkImportBundles;
    use RefreshDatabase;

    private function institutionsBundle(): string
    {
        return $this->buildMinimalBundle([
            'tenant_config.csv' => <<<'CSV'
tenant_code,tenant_name
IRME001,IRME INSTITUTE
CSV,
            'sites.csv' => <<<'CSV'
site_code,site_name,domain,tenant_code,status,default_site
IRME-MAIN,IRME Main,irme.in,IRME001,active,yes
CSV,
            'institutions.csv' => <<<'CSV'
institution_code,institution_name,city,state,country,status
IRME-DEOBAND,IRME INSTITUTE,Deoband,Uttar Pradesh,India,active
IRME-JUNGPURA,IRME Jungpura Centre,New Delhi,Delhi,India,draft
CSV,
            'course_availability.csv' => <<<'CSV'
course_code,site_code,institution_code,status
CMS-ED,IRME-MAIN,IRME-DEOBAND,draft
CSV,
        ]);
    }

    public function test_matches_existing_deoband_institution_and_backfills_code(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        $this->createTenantSiteWithCode($tenant, 'IRME-MAIN', [
            'primary_domain' => 'irme.in',
            'metadata' => [],
        ]);

        $existing = new Institution([
            'uuid' => (string) str()->uuid(),
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme-institute-deoband',
            'city' => 'Deoband',
            'state' => 'Uttar Pradesh',
            'country' => 'India',
            'status' => CatalogueStatus::Active->value,
        ]);
        $existing->tenant_id = $tenant->id;
        $existing->save();
        $existingId = $existing->id;

        $report = $this->decodeReportAfter(function (): void {
            $this->dryRunBulkImport($this->institutionsBundle(), 'irme001', 'IRME-MAIN');
        }, 'irme001');

        $deobandEntries = collect($report['entries'] ?? [])
            ->where('entity', 'institution')
            ->where('key', 'IRME-DEOBAND');
        $this->assertTrue($deobandEntries->contains(fn (array $e): bool => ($e['action'] ?? null) === 'update'));
        $this->assertFalse($deobandEntries->contains(fn (array $e): bool => ($e['action'] ?? null) === 'insert'));

        $this->withLocalEnvironment(function (): void {
            $this->commitBulkImport($this->institutionsBundle(), 'irme001', 'IRME-MAIN');
        });

        $existing->refresh();
        $this->assertSame($existingId, $existing->id);
        $this->assertSame('IRME-DEOBAND', $existing->institution_code);
        $this->assertSame(1, Institution::query()->where('tenant_id', $tenant->id)->where('city', 'Deoband')->count());
    }

    public function test_ambiguous_institution_name_city_is_rejected(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        $this->createTenantSiteWithCode($tenant, 'IRME-MAIN', [
            'primary_domain' => 'irme.in',
            'metadata' => [],
        ]);

        foreach (['a', 'b'] as $suffix) {
            $dup = new Institution([
                'uuid' => (string) str()->uuid(),
                'name' => 'IRME INSTITUTE',
                'slug' => 'irme-institute-'.$suffix,
                'city' => 'Deoband',
                'status' => CatalogueStatus::Active->value,
            ]);
            $dup->tenant_id = $tenant->id;
            $dup->save();
        }

        $report = $this->decodeReportAfter(function (): void {
            $this->artisan('tenant:bulk-import', [
                'bundle' => $this->institutionsBundle(),
                '--tenant' => 'irme001',
                '--site' => 'IRME-MAIN',
            ])->assertFailed();
        }, 'irme001');

        $this->assertGreaterThan(0, $report['conflicts'] ?? 0);
        $this->assertTrue(
            collect($report['entries'] ?? [])->contains(
                fn (array $e): bool => ($e['action'] ?? null) === 'conflict'
                    && str_contains((string) ($e['message'] ?? ''), 'Ambiguous institution'),
            ),
        );
    }

    public function test_cross_tenant_institution_is_not_matched(): void
    {
        $tenantA = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        $this->createTenantSiteWithCode($tenantA, 'IRME-MAIN', [
            'primary_domain' => 'irme.in',
            'metadata' => [],
        ]);

        $tenantB = Tenant::factory()->create(['slug' => 'other', 'external_code' => 'OTHER']);
        $foreign = new Institution([
            'uuid' => (string) str()->uuid(),
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme-institute-foreign',
            'city' => 'Deoband',
            'status' => CatalogueStatus::Active->value,
        ]);
        $foreign->tenant_id = $tenantB->id;
        $foreign->save();

        $report = $this->decodeReportAfter(function (): void {
            $this->dryRunBulkImport($this->institutionsBundle(), 'irme001', 'IRME-MAIN');
        }, 'irme001');

        $this->assertTrue(
            collect($report['entries'] ?? [])->contains(
                fn (array $e): bool => ($e['action'] ?? null) === 'insert'
                    && ($e['key'] ?? null) === 'IRME-DEOBAND',
            ),
        );
    }

    public function test_materially_different_city_is_not_overwritten(): void
    {
        $tenant = Tenant::factory()->create([
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme001',
            'external_code' => null,
        ]);
        $this->createTenantSiteWithCode($tenant, 'IRME-MAIN', [
            'primary_domain' => 'irme.in',
            'metadata' => [],
        ]);

        // Same name but different city — code match via name+city won't hit; if we force code later,
        // material conflict applies when matched by code with conflicting city.
        $existing = new Institution([
            'uuid' => (string) str()->uuid(),
            'name' => 'IRME INSTITUTE',
            'slug' => 'irme-deoband',
            'city' => 'Saharanpur',
            'status' => CatalogueStatus::Active->value,
        ]);
        $existing->tenant_id = $tenant->id;
        $existing->institution_code = 'IRME-DEOBAND';
        $existing->save();

        $report = $this->decodeReportAfter(function (): void {
            $this->artisan('tenant:bulk-import', [
                'bundle' => $this->institutionsBundle(),
                '--tenant' => 'irme001',
                '--site' => 'IRME-MAIN',
            ])->assertFailed();
        }, 'irme001');

        $this->assertTrue(
            collect($report['entries'] ?? [])->contains(
                fn (array $e): bool => ($e['action'] ?? null) === 'conflict'
                    && str_contains((string) ($e['message'] ?? ''), 'materially different'),
            ),
        );

        $existing->refresh();
        $this->assertSame('Saharanpur', $existing->city);
    }
}
