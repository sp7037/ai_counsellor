<?php

namespace App\Enums\Tenancy;

enum TenantSiteDomainType: string
{
    case Primary = 'primary';
    case Alias = 'alias';
    case Subdomain = 'subdomain';

    public function label(): string
    {
        return match ($this) {
            self::Primary => 'Primary',
            self::Alias => 'Alias',
            self::Subdomain => 'Subdomain',
        };
    }
}
