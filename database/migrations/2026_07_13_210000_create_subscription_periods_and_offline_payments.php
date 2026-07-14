<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_periods', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->string('period_type', 64);
            $table->string('source', 64);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 32)->default('active');
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->foreignId('payment_order_id')->nullable()->constrained('payment_orders')->nullOnDelete();
            $table->unsignedBigInteger('offline_payment_id')->nullable();
            $table->string('offline_payment_reference', 128)->nullable();
            $table->string('payment_method', 64)->nullable();
            $table->string('reason', 1000)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->string('external_reference', 191)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            $table->index('subscription_id');
            $table->index('plan_id');
            $table->index('starts_at');
            $table->index('ends_at');
            $table->index('source');
            $table->index(['tenant_id', 'starts_at']);
            $table->index(['payment_order_id', 'payment_id']);
            $table->index(['offline_payment_reference', 'payment_method'], 'sub_periods_offline_ref_method_idx');
        });

        Schema::create('offline_payments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->foreignId('subscription_period_id')->nullable()->constrained('subscription_periods')->nullOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('payment_method', 64);
            $table->string('reference', 128);
            $table->dateTime('paid_at');
            $table->text('note')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'payment_method', 'reference'], 'offline_payments_tenant_method_ref_unique');
            $table->index('tenant_id');
            $table->index('subscription_id');
            $table->index('subscription_period_id');
            $table->index('plan_id');
            $table->index('paid_at');
            $table->index(['reference', 'payment_method']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_payments');
        Schema::dropIfExists('subscription_periods');
    }
};
