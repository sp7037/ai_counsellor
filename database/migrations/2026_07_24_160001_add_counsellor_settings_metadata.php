<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P4D: store tenant/site AI counsellor settings (contacts + progressive qualification)
 * without baking institution-specific defaults into the platform.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('tenant_settings', 'metadata')) {
                $table->json('metadata')->nullable()->after('human_transfer_message');
            }
        });

        Schema::table('tenant_sites', function (Blueprint $table): void {
            if (! Schema::hasColumn('tenant_sites', 'metadata')) {
                $table->json('metadata')->nullable()->after('notes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            if (Schema::hasColumn('tenant_settings', 'metadata')) {
                $table->dropColumn('metadata');
            }
        });

        Schema::table('tenant_sites', function (Blueprint $table): void {
            if (Schema::hasColumn('tenant_sites', 'metadata')) {
                $table->dropColumn('metadata');
            }
        });
    }
};
