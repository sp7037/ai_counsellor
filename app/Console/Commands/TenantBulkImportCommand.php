<?php

namespace App\Console\Commands;

use App\Services\BulkImport\BulkImportOptions;
use App\Services\BulkImport\BulkImportOrchestrator;
use Illuminate\Console\Command;
use RuntimeException;

class TenantBulkImportCommand extends Command
{
    protected $signature = 'tenant:bulk-import
        {bundle : Path to ZIP bundle}
        {--tenant= : Tenant external_code, slug, uuid, or name}
        {--site= : Site code e.g. IRME-MAIN}
        {--dry-run : Force dry-run (default when --commit missing)}
        {--commit : Commit writes to the database}
        {--confirmation= : Must equal --tenant value for commit}
        {--ensure-tenant : Local-only create tenant if missing}';

    protected $description = 'Import tenant-scoped configuration and knowledge from a CSV ZIP bundle.';

    public function handle(BulkImportOrchestrator $orchestrator): int
    {
        $bundle = (string) $this->argument('bundle');
        $tenant = $this->option('tenant') !== null ? (string) $this->option('tenant') : null;
        $site = $this->option('site') !== null ? (string) $this->option('site') : null;
        $commit = (bool) $this->option('commit');
        $dryRun = ! $commit || (bool) $this->option('dry-run');
        $confirmation = $this->option('confirmation') !== null ? (string) $this->option('confirmation') : null;
        $ensureTenant = (bool) $this->option('ensure-tenant');

        if ($commit) {
            if ($tenant === null || $tenant === '') {
                $this->error('--tenant is required when using --commit.');

                return self::INVALID;
            }

            if ($confirmation !== $tenant) {
                $this->error('--confirmation must exactly match --tenant for commit imports.');

                return self::INVALID;
            }
        }

        if ($ensureTenant && ! app()->environment(['local', 'testing'])) {
            $this->error('--ensure-tenant is allowed only when APP_ENV=local or testing.');

            return self::INVALID;
        }

        if ($tenant === null || $tenant === '') {
            $this->error('--tenant is required.');

            return self::INVALID;
        }

        if ($site === null || $site === '') {
            $this->error('--site is required.');

            return self::INVALID;
        }

        $this->warn($dryRun
            ? 'DRY-RUN mode: no database writes will be performed.'
            : 'COMMIT mode: changes will be written transactionally.');

        try {
            $result = $orchestrator->run(new BulkImportOptions(
                bundlePath: $bundle,
                tenantIdentifier: $tenant,
                siteCode: $site,
                dryRun: $dryRun,
                ensureTenant: $ensureTenant,
            ));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $summary = $result['report']['summary'];
        $tenantModel = $result['tenant'];
        $resolution = $summary['resolution'] ?? [];

        $this->table(
            ['Metric', 'Count'],
            [
                ['Inserted', $summary['inserted']],
                ['Updated', $summary['updated']],
                ['Skipped', $summary['skipped']],
                ['Errors', $summary['errors']],
                ['Conflicts', $summary['conflicts'] ?? 0],
                ['Blocked publish', $summary['blocked_publish']],
            ],
        );

        $this->line('Tenant: '.($resolution['tenant']['tenant_display_name'] ?? $tenantModel->name)
            .' code='.($resolution['tenant']['tenant_code'] ?? $tenantModel->external_code ?? 'n/a')
            .' matched_existing='.(($resolution['tenant']['matched_existing_tenant'] ?? false) ? 'yes' : 'no'));

        if ($result['site'] ?? null) {
            $this->line('Site: '.($resolution['site']['site_name'] ?? $result['site']->name)
                .' code='.($resolution['site']['site_code'] ?? $site)
                .' domain='.($resolution['site']['site_domain'] ?? $result['site']->primary_domain ?? 'n/a')
                .' matched_existing='.(($resolution['site']['matched_existing_site'] ?? false) ? 'yes' : 'no')
                .' created_from_bundle='.((($resolution['site']['created_from_bundle'] ?? false) === true) ? 'true' : 'false')
                .' matched_by='.($resolution['site']['matched_by'] ?? 'n/a'));
        }

        $this->line('JSON report: '.$result['report']['json']);
        $this->line('CSV report: '.$result['report']['csv']);

        if (($summary['errors'] ?? 0) > 0) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
