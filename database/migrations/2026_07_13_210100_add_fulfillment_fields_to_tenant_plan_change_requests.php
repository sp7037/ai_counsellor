<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tenant_plan_change_requests')) {
            return;
        }

        Schema::table('tenant_plan_change_requests', function (Blueprint $table): void {
            $table->foreignId('approved_by')->nullable()->after('reviewed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->foreignId('rejected_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            $table->text('decision_note')->nullable()->after('admin_note');
            $table->string('fulfillment_mode', 64)->nullable()->after('decision_note');
            $table->boolean('payment_required')->default(false)->after('fulfillment_mode');
            $table->timestamp('activated_at')->nullable()->after('payment_required');
            $table->foreignId('payment_order_id')->nullable()->after('activated_at')->constrained('payment_orders')->nullOnDelete();
            $table->foreignId('offline_payment_id')->nullable()->after('payment_order_id')->constrained('offline_payments')->nullOnDelete();
            $table->foreignId('subscription_period_id')->nullable()->after('offline_payment_id')->constrained('subscription_periods')->nullOnDelete();

            $table->index(['tenant_id', 'payment_required'], 'plan_requests_tenant_payment_required_idx');
            $table->index(['tenant_id', 'fulfillment_mode'], 'plan_requests_tenant_fulfillment_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('tenant_plan_change_requests')) {
            return;
        }

        Schema::table('tenant_plan_change_requests', function (Blueprint $table): void {
            $table->dropIndex('plan_requests_tenant_payment_required_idx');
            $table->dropIndex('plan_requests_tenant_fulfillment_idx');

            $table->dropForeign(['approved_by']);
            $table->dropForeign(['rejected_by']);
            $table->dropForeign(['payment_order_id']);
            $table->dropForeign(['offline_payment_id']);
            $table->dropForeign(['subscription_period_id']);

            $table->dropColumn([
                'approved_by',
                'approved_at',
                'rejected_by',
                'rejected_at',
                'decision_note',
                'fulfillment_mode',
                'payment_required',
                'activated_at',
                'payment_order_id',
                'offline_payment_id',
                'subscription_period_id',
            ]);
        });
    }
};
