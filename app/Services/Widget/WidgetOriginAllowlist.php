<?php

namespace App\Services\Widget;

use App\Models\TenantSite;

class WidgetOriginAllowlist
{
    public function __construct(
        private readonly OriginValidator $originValidator,
        private readonly WidgetDomainMatcher $domainMatcher,
    ) {}

    public function allowedOrigin(?string $origin, ?string $referer = null, ?TenantSite $site = null): ?string
    {
        if ($origin === null || trim($origin) === '') {
            return null;
        }

        if ($this->originValidator->isAllowedLocalOrigin($origin)) {
            return $origin;
        }

        $originHost = $this->originValidator->extractOriginDomain($origin, $referer);

        if ($originHost === null) {
            return null;
        }

        if ($site !== null) {
            return $this->domainMatcher->isAllowedForSite($site, $originHost, $origin) ? $origin : null;
        }

        return $this->domainMatcher->isVerifiedForAnyTenant($originHost) ? $origin : null;
    }
}
