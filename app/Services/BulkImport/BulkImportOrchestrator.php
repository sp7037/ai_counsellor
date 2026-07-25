<?php

namespace App\Services\BulkImport;

use App\Services\BulkImport\Importers\AssistantWidgetImporter;
use App\Services\BulkImport\Importers\CourseAliasImporter;
use App\Services\BulkImport\Importers\CourseAvailabilityImporter;
use App\Services\BulkImport\Importers\CourseImporter;
use App\Services\BulkImport\Importers\DocumentImporter;
use App\Services\BulkImport\Importers\EligibilityImporter;
use App\Services\BulkImport\Importers\FeeImporter;
use App\Services\BulkImport\Importers\InstitutionImporter;
use App\Services\BulkImport\Importers\KnowledgeItemImporter;
use App\Services\BulkImport\Importers\LocationImporter;
use App\Services\BulkImport\Importers\OfficeHoursImporter;
use App\Services\BulkImport\Importers\ServiceImporter;
use App\Services\BulkImport\Importers\SiteImporter;
use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class BulkImportOrchestrator
{
    /** @var list<AbstractEntityImporter> */
    private array $importers;

    public function __construct(
        private readonly BundleReader $bundleReader,
        private readonly CsvSchemaValidator $schemaValidator,
        private readonly TenantSiteResolver $tenantSiteResolver,
        private readonly PublicationGuard $publicationGuard,
        private readonly RowNormalizer $rowNormalizer,
        private readonly ImportAuditLogger $auditLogger,
        SiteImporter $siteImporter,
        InstitutionImporter $institutionImporter,
        LocationImporter $locationImporter,
        CourseImporter $courseImporter,
        CourseAliasImporter $courseAliasImporter,
        ServiceImporter $serviceImporter,
        OfficeHoursImporter $officeHoursImporter,
        AssistantWidgetImporter $assistantWidgetImporter,
        CourseAvailabilityImporter $courseAvailabilityImporter,
        FeeImporter $feeImporter,
        EligibilityImporter $eligibilityImporter,
        DocumentImporter $documentImporter,
        KnowledgeItemImporter $knowledgeItemImporter,
    ) {
        $this->importers = [
            $siteImporter,
            $institutionImporter,
            $locationImporter,
            $courseImporter,
            $courseAliasImporter,
            $serviceImporter,
            $officeHoursImporter,
            $assistantWidgetImporter,
            $courseAvailabilityImporter,
            $feeImporter,
            $eligibilityImporter,
            $documentImporter,
            $knowledgeItemImporter,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function run(BulkImportOptions $options): array
    {
        $bundle = $this->bundleReader->open($options->bundlePath);

        try {
            $this->assertRequiredFiles($bundle['files']);

            $tenantConfigRows = $this->safeRead($bundle['extract_path'], 'tenant_config.csv');
            $tenantConfig = $tenantConfigRows[0] ?? [];
            $siteRows = $this->safeRead($bundle['extract_path'], 'sites.csv');

            $tenant = $this->tenantSiteResolver->resolveTenant(
                $options->tenantIdentifier,
                $tenantConfig,
                $options->ensureTenant,
                $options->dryRun,
            );

            $tenantContext = app(TenantContext::class);
            $tenantContext->setFromWidgetGateway($tenant);
            $tenantContext->enforceIsolation();

            $report = new ImportReport(
                $options->dryRun,
                $options->bundlePath,
                $options->tenantIdentifier,
            );

            $this->tenantSiteResolver->applyTenantConfig($tenant, $tenantConfig, $options->dryRun);

            $context = new ImportContext(
                tenant: $tenant,
                site: $this->resolveInitialSite($tenant, $options, $siteRows),
                dryRun: $options->dryRun,
                report: $report,
                publicationGuard: $this->publicationGuard,
                normalizer: $this->rowNormalizer,
                siteResolver: $this->tenantSiteResolver,
            );

            if ($siteRows !== []) {
                $this->schemaValidator->validate('sites.csv', $siteRows);
                $this->runImporter($this->importerForFile('sites.csv'), $siteRows, $context);
            }

            $context->site = $this->resolveContextSite($tenant, $options, $siteRows, $context);

            $runner = function () use ($bundle, $context): void {
                foreach ($this->importers as $importer) {
                    if ($importer->importKey() === 'sites') {
                        continue;
                    }

                    $rows = $this->bundleReader->readCsv($bundle['extract_path'], $importer->fileName());
                    $this->schemaValidator->validate($importer->fileName(), $rows);
                    $this->runImporter($importer, $rows, $context);
                }
            };

            if ($options->dryRun) {
                $runner();
            } else {
                DB::transaction(function () use ($runner): void {
                    $runner();
                });
            }

            $written = $report->write();

            if (! $options->dryRun) {
                $this->auditLogger->logBatch(
                    tenantId: $tenant->id,
                    tenantSiteId: $context->site->id ?? null,
                    bundlePath: $options->bundlePath,
                    tenantIdentifier: $options->tenantIdentifier,
                    committed: true,
                    summary: $written['summary'],
                    jsonPath: $written['json'],
                    csvPath: $written['csv'],
                );
            }

            return [
                'tenant' => $tenant,
                'site' => $context->site,
                'report' => $written,
                'dry_run' => $options->dryRun,
            ];
        } catch (Throwable $exception) {
            throw $exception;
        } finally {
            app(TenantContext::class)->clear();
            $this->bundleReader->cleanup($bundle['extract_path']);
        }
    }

    /**
     * @param  list<string>  $files
     */
    private function assertRequiredFiles(array $files): void
    {
        $missing = array_values(array_diff(BulkImportSchemas::requiredBundleFiles(), $files));

        if ($missing !== []) {
            throw new RuntimeException('Bundle missing required CSV files: '.implode(', ', $missing));
        }
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function safeRead(string $extractPath, string $fileName): array
    {
        if (! is_file($extractPath.DIRECTORY_SEPARATOR.$fileName)) {
            return [];
        }

        return $this->bundleReader->readCsv($extractPath, $fileName);
    }

    /**
     * @param  list<array<string, string|null>>  $rows
     */
    private function runImporter(AbstractEntityImporter $importer, array $rows, ImportContext $context): void
    {
        $normalizedRows = array_map(
            fn (array $row): array => $context->normalizer->normalizeRow($row),
            $rows,
        );

        $importer->import($normalizedRows, $context);
    }

    private function importerForFile(string $fileName): AbstractEntityImporter
    {
        foreach ($this->importers as $importer) {
            if ($importer->fileName() === $fileName) {
                return $importer;
            }
        }

        throw new RuntimeException("No importer registered for {$fileName}.");
    }

    /**
     * @param  list<array<string, string|null>>  $siteRows
     */
    private function resolveInitialSite(\App\Models\Tenant $tenant, BulkImportOptions $options, array $siteRows): \App\Models\TenantSite
    {
        if ($options->siteCode !== null) {
            $existing = $this->tenantSiteResolver->findSiteByCode($tenant, $options->siteCode);

            if ($existing !== null) {
                return $existing;
            }
        }

        $existing = $tenant->sites()->where('is_default', true)->first()
            ?? $tenant->sites()->first();

        if ($existing !== null) {
            return $existing;
        }

        $siteCode = $options->siteCode
            ?? ($siteRows[0]['site_code'] ?? 'IMPORT-SITE');

        return new \App\Models\TenantSite([
            'tenant_id' => $tenant->id,
            'name' => $siteRows[0]['site_name'] ?? $siteCode,
            'metadata' => ['site_code' => $siteCode],
        ]);
    }

    /**
     * @param  list<array<string, string|null>>  $siteRows
     */
    private function resolveContextSite(
        \App\Models\Tenant $tenant,
        BulkImportOptions $options,
        array $siteRows,
        ImportContext $context,
    ): \App\Models\TenantSite {
        try {
            return $this->tenantSiteResolver->resolveSite($tenant, $options->siteCode, $siteRows);
        } catch (RuntimeException) {
            $preferredCode = $options->siteCode ?? ($siteRows[0]['site_code'] ?? null);

            if ($preferredCode !== null && isset($context->sitesByCode[$preferredCode])) {
                return $context->sitesByCode[$preferredCode];
            }

            if ($context->sitesByCode !== []) {
                return reset($context->sitesByCode);
            }

            return $context->site;
        }
    }
}
