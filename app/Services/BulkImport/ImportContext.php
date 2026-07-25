<?php

namespace App\Services\BulkImport;

use App\Models\Course;
use App\Models\Institution;
use App\Models\Location;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantSite;

class ImportContext
{
    /** @var array<string, TenantSite> */
    public array $sitesByCode = [];

    /** @var array<string, Institution> */
    public array $institutionsByCode = [];

    /** @var array<string, Location> */
    public array $locationsByCode = [];

    /** @var array<string, Course> */
    public array $coursesByCode = [];

    /** @var array<string, Service> */
    public array $servicesByCode = [];

    /** @var array<string, true> */
    public array $seenAliasKeys = [];

    public function __construct(
        public readonly Tenant $tenant,
        public TenantSite $site,
        public readonly bool $dryRun,
        public readonly ImportReport $report,
        public readonly PublicationGuard $publicationGuard,
        public readonly RowNormalizer $normalizer,
        public readonly TenantSiteResolver $siteResolver,
    ) {}

    public function courseByCode(?string $code): ?Course
    {
        $code = $this->normalizer->normalizeCourseCode($code);

        return $code === null ? null : ($this->coursesByCode[$code] ?? null);
    }

    public function institutionByCode(?string $code): ?Institution
    {
        $code = $this->normalizer->normalizeScalar($code);

        return $code === null ? null : ($this->institutionsByCode[$code] ?? null);
    }

    public function locationByCode(?string $code): ?Location
    {
        $code = $this->normalizer->normalizeScalar($code);

        return $code === null ? null : ($this->locationsByCode[$code] ?? null);
    }

    public function serviceByCode(?string $code): ?Service
    {
        $code = $this->normalizer->normalizeScalar($code);

        return $code === null ? null : ($this->servicesByCode[$code] ?? null);
    }

    public function siteByCode(?string $code): ?TenantSite
    {
        $code = $this->normalizer->normalizeScalar($code);

        if ($code === null) {
            return $this->site;
        }

        return $this->sitesByCode[$code] ?? $this->siteResolver->findSiteByCode($this->tenant, $code);
    }
}
