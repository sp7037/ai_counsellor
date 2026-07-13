<?php

namespace App\Enums\Tenancy;

enum TenantSiteType: string
{
    case Website = 'website';
    case WebApp = 'web_app';
    case MobileApp = 'mobile_app';
    case LandingPage = 'landing_page';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Website => 'Website',
            self::WebApp => 'Web app',
            self::MobileApp => 'Mobile app',
            self::LandingPage => 'Landing page',
            self::Other => 'Other',
        };
    }
}
