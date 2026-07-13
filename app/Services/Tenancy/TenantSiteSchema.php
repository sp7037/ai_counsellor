<?php

namespace App\Services\Tenancy;

use Illuminate\Support\Facades\Schema;

class TenantSiteSchema
{
    public function isMigrated(): bool
    {
        if (! Schema::hasTable('tenant_sites')) {
            return false;
        }

        return Schema::hasColumn('leads', 'tenant_site_id')
            && Schema::hasColumn('conversations', 'tenant_site_id')
            && Schema::hasColumn('widget_keys', 'tenant_site_id');
    }
}
