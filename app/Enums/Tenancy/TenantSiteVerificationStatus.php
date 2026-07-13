<?php

namespace App\Enums\Tenancy;

enum TenantSiteVerificationStatus: string
{
    case Unverified = 'unverified';
    case Pending = 'pending';
    case Verified = 'verified';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Unverified => 'Unverified',
            self::Pending => 'Pending',
            self::Verified => 'Verified',
            self::Failed => 'Failed',
        };
    }

    public function allowsWidgetUse(): bool
    {
        return $this === self::Verified;
    }
}
