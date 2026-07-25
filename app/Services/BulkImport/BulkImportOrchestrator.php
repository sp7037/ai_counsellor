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
        private readonly LegacyMalformedAliasDetector $malformedAliasDetector,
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

            $tenantBundle = $this->tenantSiteResolver->resolveTenantWithMeta(
                $options->tenantIdentifier,
                $tenantConfig,
                $options->ensureTenant,
                $options->dryRun,
            );
            $tenant = $tenantBundle['tenant'];

            if ($options->tenantIdentifier === null || trim((string) $options->tenantIdentifier) === '') {
                throw new RuntimeException('--tenant is required.');
            }

            if ($options->siteCode === null || trim((string) $options->siteCode) === '') {
                throw new RuntimeException('--site is required.');
            }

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

            $siteResolution = $this->resolveContextSiteMeta($tenant, $options, $siteRows, $context);
            $context->site = $siteResolution['site'];

            $report->setResolution([
                'tenant' => $tenantBundle['resolution'],
                'site' => $siteResolution['resolution'],
            ]);

            $runner = function () use ($bundle, $context): void {
                foreach ($this->importers as $importer) {
                    if ($importer->importKey() === 'sites') {
                        continue;
                    }

                    $rows = $this->bundleReader->readCsv($bundle['extract_path'], $importer->fileName());
                    $this->schemaValidator->validate($importer->fileName(), $rows);
                    $this->runImporter($importer, $rows, $context);
                }

                $this->reportMalformedAliases($context);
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
            $existing = $this->tenantSiteResolver->tryResolveSite($tenant, $options->siteCode, $siteRows);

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
     * @return array{site: \App\Models\TenantSite, resolution: array<string, mixed>}
     */
    private function resolveContextSiteMeta(
        \App\Models\Tenant $tenant,
        BulkImportOptions $options,
        array $siteRows,
        ImportContext $context,
    ): array {
        $siteCode = (string) $options->siteCode;
        $domain = null;
        foreach ($siteRows as $row) {
            $code = $this->rowNormalizer->normalizeScalar($row['site_code'] ?? null);
            if ($code !== null && strcasecmp($code, $siteCode) === 0) {
                $domain = $this->rowNormalizer->normalizeScalar($row['domain'] ?? null)
                    ?? $this->rowNormalizer->normalizeScalar($row['base_url'] ?? null);
                break;
            }
        }

        $candidate = $this->tenantSiteResolver->resolveExistingSiteCandidate($tenant, $siteCode, $domain);

        if ($candidate['conflict']) {
            throw new RuntimeException(
                'Ambiguous site match for "'.$siteCode.'" within tenant. Refusing to import.',
            );
        }

        if ($candidate['site'] !== null) {
            if ($candidate['site_code_backfill_proposed']) {
                $this->tenantSiteResolver->backfillSiteCodeIfBlank(
                    $candidate['site'],
                    $siteCode,
                    $options->dryRun,
                );
            }

            $context->sitesByCode[$siteCode] = $candidate['site'];

            return [
                'site' => $candidate['site'],
                'resolution' => $this->tenantSiteResolver->siteResolutionPayload(
                    $candidate['site'],
                    $siteCode,
                    true,
                    $candidate['matched_by'],
                    $candidate['normalized_domain'],
                    $candidate['site_code_backfill_proposed'],
                ),
            ];
        }

        if (isset($context->sitesByCode[$siteCode])) {
            $site = $context->sitesByCode[$siteCode];
            $matchedExisting = (bool) $site->exists;

            return [
                'site' => $site,
                'resolution' => array_merge(
                    $this->tenantSiteResolver->siteResolutionPayload(
                        $site,
                        $siteCode,
                        $matchedExisting,
                        $matchedExisting ? 'site_code' : null,
                        $this->rowNormalizer->normalizeDomain($site->primary_domain),
                        false,
                    ),
                    [
                        'created_from_bundle' => ! $matchedExisting,
                    ],
                ),
            ];
        }

        throw new RuntimeException(
            'Site "'.$siteCode.'" was not found for the resolved tenant and was not created from sites.csv.',
        );
    }

    private function reportMalformedAliases(ImportContext $context): void
    {
        // Prefer the matched existing site so site-scoped aliases are included; when the site is
        // still virtual, scan the whole tenant so live malformed aliases are not missed.
        $siteForScan = ($context->site !== null && $context->site->exists) ? $context->site : null;

        $findings = $this->malformedAliasDetector->detect(
            $context->tenant,
            $siteForScan,
            [
                'CMS ED', 'CMSED', 'CMS-ED', 'CMS course', 'Primary Health Care',
                'Primary Health Care CMS ED', 'Community Medical Service and Essential Drugs',
                'CMS ki fee', 'CMS ED fee', 'CMS ED fees', 'CMSED fee', 'CMSED fees',
            ],
        );

        foreach ($findings as $finding) {
            $context->report->recordLegacyWarning('knowledge_aliases', 'legacy_malformed_combined_alias', [
                'tenant' => $finding['tenant_name'],
                'site' => $finding['site_name'] ?? $context->site?->name,
                'record_id' => $finding['record_id'],
                'uuid' => $finding['uuid'],
                'alias_preview' => $finding['alias_preview'],
                'recommended_action' => $finding['recommended_action'],
            ]);
        }
    }
}
