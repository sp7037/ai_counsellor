<?php

namespace App\Models;

use App\Enums\Billing\PlanChangeFulfillmentMode;
use App\Enums\Billing\PlanChangeRequestStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class TenantPlanChangeRequest extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'requested_by',
        'current_plan_id',
        'requested_plan_id',
        'direction',
        'reason',
        'status',
        'reviewed_by',
        'reviewed_at',
        'admin_note',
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
    ];

    protected static function booted(): void
    {
        static::creating(function (TenantPlanChangeRequest $request): void {
            if (empty($request->uuid)) {
                $request->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => PlanChangeRequestStatus::class,
            'fulfillment_mode' => PlanChangeFulfillmentMode::class,
            'payment_required' => 'boolean',
            'reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function currentPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'current_plan_id');
    }

    public function requestedPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'requested_plan_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    public function offlinePayment(): BelongsTo
    {
        return $this->belongsTo(OfflinePayment::class);
    }

    public function subscriptionPeriod(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPeriod::class);
    }
}
