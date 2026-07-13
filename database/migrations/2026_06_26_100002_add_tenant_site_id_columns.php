<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('widget_keys', function (Blueprint $table) {
            $table->foreignId('tenant_site_id')->nullable()->after('tenant_id')->constrained()->nullOnDelete();
            $table->index(['tenant_id', 'tenant_site_id']);
        });

        Schema::table('widget_sessions', function (Blueprint $table) {
            $table->foreignId('tenant_site_id')->nullable()->after('tenant_id')->constrained()->nullOnDelete();
            $table->index(['tenant_id', 'tenant_site_id']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('tenant_site_id')->nullable()->after('tenant_id')->constrained()->nullOnDelete();
            $table->index(['tenant_id', 'tenant_site_id']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('tenant_site_id')->nullable()->after('tenant_id')->constrained()->nullOnDelete();
            $table->index(['tenant_id', 'tenant_site_id']);
        });

        Schema::table('knowledge_items', function (Blueprint $table) {
            $table->foreignId('tenant_site_id')->nullable()->after('tenant_id')->constrained()->nullOnDelete();
            $table->index(['tenant_id', 'tenant_site_id']);
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tenant_site_id');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tenant_site_id');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tenant_site_id');
        });

        Schema::table('widget_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tenant_site_id');
        });

        Schema::table('widget_keys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tenant_site_id');
        });
    }
};
