<?php

namespace App\Enums\Billing;

enum SubscriptionSource: string
{
    case Manual = 'manual';
    case Trial = 'trial';
    case Platform = 'platform';
    case Payment = 'payment';
    case Complimentary = 'complimentary';
    case OfflinePayment = 'offline_payment';
    case AdminCorrection = 'admin_correction';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::Trial => 'Trial',
            self::Platform => 'Platform',
            self::Payment => 'Payment',
            self::Complimentary => 'Complimentary',
            self::OfflinePayment => 'Offline payment',
            self::AdminCorrection => 'Administrative correction',
        };
    }
}
