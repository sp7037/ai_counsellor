<?php

namespace App\Enums\Billing;

enum SubscriptionPeriodStatus: string
{
    case Active = 'active';
    case Superseded = 'superseded';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Legacy = 'legacy';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Superseded => 'Superseded',
            self::Cancelled => 'Cancelled',
            self::Expired => 'Expired',
            self::Legacy => 'Legacy',
        };
    }
}
