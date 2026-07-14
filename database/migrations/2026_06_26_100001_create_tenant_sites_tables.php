<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tenant_sites')) {
            Schema::create('tenant_sites', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
                $table->string('name');
                $table->string('type')->default('website');
                $table->string('primary_domain')->nullable();
                $table->string('status')->default('active');
                $table->string('verification_status')->default('verified');
                $table->string('verification_method')->nullable();
                $table->string('verification_token')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->json('allowed_origins')->nullable();
                $table->json('allowed_paths')->nullable();
                $table->text('notes')->nullable();
                $table->boolean('is_default')->default(false);
                $table->timestamp('last_seen_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['tenant_id', 'status']);
                $table->index(['tenant_id', 'is_default']);
            });
        }

        if (! Schema::hasTable('tenant_site_domains')) {
            Schema::create('tenant_site_domains', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_site_id')->constrained()->cascadeOnDelete();
                $table->string('domain');
                $table->string('normalized_domain');
                $table->string('type')->default('primary');
                $table->string('verification_status')->default('verified');
                $table->string('verification_token')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('last_blocked_at')->nullable();
                $table->timestamps();

                $table->unique(['tenant_site_id', 'normalized_domain']);
                $table->index(['normalized_domain', 'verification_status']);
            });
        }

        if (! Schema::hasTable('tenant_site_users')) {
            Schema::create('tenant_site_users', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('tenant_site_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['tenant_site_id', 'user_id']);
                $table->index(['tenant_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('tenant_site_access_logs')) {
            Schema::create('tenant_site_access_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('tenant_site_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('widget_key_id')->nullable()->constrained()->nullOnDelete();
                $table->string('origin')->nullable();
                $table->string('referer')->nullable();
                $table->string('normalized_domain')->nullable();
                $table->string('action');
                $table->string('reason')->nullable();
                $table->string('ip', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->string('request_path')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['tenant_id', 'created_at']);
                $table->index(['tenant_site_id', 'created_at']);
                $table->index(['normalized_domain', 'action', 'created_at'], 'tenant_site_logs_domain_action_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_site_access_logs');
        Schema::dropIfExists('tenant_site_users');
        Schema::dropIfExists('tenant_site_domains');
        Schema::dropIfExists('tenant_sites');
    }
};