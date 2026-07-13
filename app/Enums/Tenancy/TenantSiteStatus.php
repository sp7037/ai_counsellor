<?php

namespace App\Enums\Tenancy;

enum TenantSiteStatus: string
{
    case Active = 'active';
    case PendingVerification = 'pending_verification';
    case Suspended = 'suspended';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::PendingVerification => 'Pending verification',
            self::Suspended => 'Suspended',
            self::Archived => 'Archived',
        };
    }

    public function countsTowardSiteLimit(): bool
    {
        return in_array($this, [self::Active, self::PendingVerification], true);
    }

    public function allowsWidgetUse(): bool
    {
        return $this === self::Active;
    }
}
