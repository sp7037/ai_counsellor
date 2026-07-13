<?php

namespace App\Enums\Tenancy;

enum TenantSiteVerificationMethod: string
{
    case DnsTxt = 'dns_txt';
    case HtmlFile = 'html_file';
    case MetaTag = 'meta_tag';
    case ManualAdmin = 'manual_admin';

    public function label(): string
    {
        return match ($this) {
            self::DnsTxt => 'DNS TXT record',
            self::HtmlFile => 'HTML file upload',
            self::MetaTag => 'Meta tag',
            self::ManualAdmin => 'Manual admin approval',
        };
    }
}
