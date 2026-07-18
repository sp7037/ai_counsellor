<?php

namespace App\Services\Tenancy;

use App\Models\Tenant;
use App\Models\TenantSite;
use Illuminate\Validation\ValidationException;

class TenantSiteOwnershipService
{
    public function resolve(Tenant $tenant, TenantSite|int $site): TenantSite
    {
        $resolved = $site instanceof TenantSite
            ? $site
            : TenantSite::query()->withoutGlobalScopes()->find($site);

        if ($resolved === null || $resolved->tenant_id !== $tenant->id) {
            throw ValidationException::withMessages([
                'tenant_site_id' => 'The selected site is not available for this organisation.',
            ]);
        }

        return $resolved;
    }

    public function assertBelongsToTenant(Tenant $tenant, TenantSite $site): void
    {
        $this->resolve($tenant, $site);
    }
}
