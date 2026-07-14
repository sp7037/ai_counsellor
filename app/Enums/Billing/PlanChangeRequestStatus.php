<?php

namespace App\Enums\Billing;

enum PlanChangeRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case PaymentRequired = 'payment_required';
    case Fulfilled = 'fulfilled';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Approved => 'Approved',
            self::PaymentRequired => 'Payment required',
            self::Fulfilled => 'Fulfilled',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
        };
    }
}
