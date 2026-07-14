<?php

namespace App\Enums\Billing;

enum OfflinePaymentMethod: string
{
    case BankTransfer = 'bank_transfer';
    case Upi = 'upi';
    case Cash = 'cash';
    case Cheque = 'cheque';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::BankTransfer => 'Bank transfer',
            self::Upi => 'UPI',
            self::Cash => 'Cash',
            self::Cheque => 'Cheque',
            self::Other => 'Other',
        };
    }
}
