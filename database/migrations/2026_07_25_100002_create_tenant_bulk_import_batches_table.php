<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenant_bulk_import_batches')) {
            return;
        }

        Schema::create('tenant_bulk_import_batches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('tenant_site_id')->nullable();
            $table->string('bundle_path', 512);
            $table->string('tenant_identifier', 160)->nullable();
            $table->boolean('committed')->default(false);
            $table->unsignedInteger('inserted')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->unsignedInteger('blocked_publish')->default(0);
            $table->string('report_json_path', 512)->nullable();
            $table->string('report_csv_path', 512)->nullable();
            $table->json('summary')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'committed', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_bulk_import_batches');
    }
};
