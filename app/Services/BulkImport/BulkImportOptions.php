<?php

namespace App\Services\BulkImport;

class BulkImportOptions
{
    public function __construct(
        public readonly string $bundlePath,
        public readonly ?string $tenantIdentifier,
        public readonly ?string $siteCode,
        public readonly bool $dryRun,
        public readonly bool $ensureTenant,
    ) {}
}
