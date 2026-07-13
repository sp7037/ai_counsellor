<?php

namespace App\Enums\Tenancy;

enum TenantSiteAccessAction: string
{
    case Allowed = 'allowed';
    case Blocked = 'blocked';
    case Suspicious = 'suspicious';
    case LimitExceeded = 'limit_exceeded';

    public function label(): string
    {
        return match ($this) {
            self::Allowed => 'Allowed',
            self::Blocked => 'Blocked',
            self::Suspicious => 'Suspicious',
            self::LimitExceeded => 'Limit exceeded',
        };
    }
}
