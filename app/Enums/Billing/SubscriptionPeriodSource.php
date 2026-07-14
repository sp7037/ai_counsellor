<?php

namespace App\Enums\Billing;

enum SubscriptionPeriodSource: string
{
    case OnlinePayment = 'online_payment';
    case OfflinePayment = 'offline_payment';
    case Complimentary = 'complimentary';
    case Trial = 'trial';
    case TrialExtension = 'trial_extension';
    case AdminCorrection = 'admin_correction';
    case LegacyManual = 'legacy_manual';
    case VerifiedPaymentRenewal = 'verified_payment_renewal';

    public function label(): string
    {
        return match ($this) {
            self::OnlinePayment => 'Online payment',
            self::OfflinePayment => 'Offline payment',
            self::Complimentary => 'Complimentary',
            self::Trial => 'Trial',
            self::TrialExtension => 'Trial extension',
            self::AdminCorrection => 'Administrative correction',
            self::LegacyManual => 'Manual / legacy',
            self::VerifiedPaymentRenewal => 'Verified payment renewal',
        };
    }
}
