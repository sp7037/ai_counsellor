<?php

namespace App\Models;

use App\Enums\Billing\SubscriptionPeriodSource;
use App\Enums\Billing\SubscriptionPeriodStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[Fillable([
    'uuid',
    'tenant_id',
    'subscription_id',
    'plan_id',
    'period_type',
    'source',
    'starts_at',
    'ends_at',
    'status',
    'amount_minor',
    'currency',
    'payment_id',
    'payment_order_id',
    'offline_payment_id',
    'offline_payment_reference',
    'payment_method',
    'reason',
    'note',
    'created_by',
    'idempotency_key',
    'external_reference',
    'metadata',
])]
class SubscriptionPeriod extends Model
{
    use BelongsToTenant;

    protected static function booted(): void
    {
        static::creating(function (SubscriptionPeriod $period): void {
            if (empty($period->uuid)) {
                $period->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'source' => SubscriptionPeriodSource::class,
            'status' => SubscriptionPeriodStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'amount_minor' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class);
    }

    public function offlinePayment(): BelongsTo
    {
        return $this->belongsTo(OfflinePayment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
