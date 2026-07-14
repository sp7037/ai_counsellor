<?php

namespace App\Enums\Billing;

enum PlanChangeFulfillmentMode: string
{
    case PaymentRequired = 'payment_required';
    case OnlinePayment = 'online_payment';
    case Complimentary = 'complimentary';
    case OfflinePayment = 'offline_payment';

    public function label(): string
    {
        return match ($this) {
            self::PaymentRequired => 'Payment required',
            self::OnlinePayment => 'Online payment',
            self::Complimentary => 'Complimentary access',
            self::OfflinePayment => 'Offline payment',
        };
    }
}
