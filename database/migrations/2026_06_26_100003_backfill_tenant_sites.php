<?php

use App\Services\Tenancy\TenantSiteBackfillService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(TenantSiteBackfillService::class)->backfillAll();
    }

    public function down(): void
    {
        // Data backfill is not reversed automatically.
    }
};
