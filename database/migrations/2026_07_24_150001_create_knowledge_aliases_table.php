<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_aliases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('tenant_site_id')->nullable();
            $table->foreignId('knowledge_item_id')->nullable()->constrained('knowledge_items')->nullOnDelete();
            $table->string('canonical_label', 200);
            $table->string('alias', 200);
            $table->string('alias_normalized', 200);
            $table->string('locale', 16)->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedSmallInteger('priority')->default(100);
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'alias_normalized'], 'ka_tenant_status_norm_idx');
            $table->index(['tenant_id', 'tenant_site_id'], 'ka_tenant_site_idx');
            $table->index(
                ['tenant_id', 'tenant_site_id', 'alias_normalized'],
                'ka_tenant_site_alias_idx',
            );
        });

        // Avoid composite FK on nullable site for SQLite/MySQL portability; ownership
        // is enforced in application queries (tenant_id + optional tenant_site_id).
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_aliases');
    }
};
