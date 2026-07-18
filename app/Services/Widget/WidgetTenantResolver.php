<?php

namespace App\Services\Widget;

use App\Enums\Tenancy\TenantSiteAccessAction;
use App\Enums\Widget\WidgetKeyStatus;
use App\Exceptions\Widget\WidgetGatewayDeniedException;
use App\Models\Tenant;
use App\Models\TenantSite;
use App\Models\WidgetKey;
use App\Services\Tenancy\TenantSiteAccessLogger;
use App\Services\Tenancy\TenantSiteService;
use Illuminate\Http\Request;

class WidgetTenantResolver
{
    public function __construct(
        private readonly OriginValidator $originValidator,
        private readonly WidgetDomainMatcher $domainMatcher,
        private readonly TenantSiteService $siteService,
        private readonly TenantSiteAccessLogger $accessLogger,
    ) {}

    public function resolve(string $publicKey, ?string $origin, ?string $referer = null, ?Request $request = null): array
    {
        $widgetKey = WidgetKey::query()
            ->withoutGlobalScopes()
            ->where('public_key', $publicKey)
            ->first();

        if ($widgetKey === null) {
            $this->logBlocked(null, null, null, $origin, $referer, 'invalid_widget_key', $request);

            throw new WidgetGatewayDeniedException('Widget key is invalid.', 'invalid_widget_key');
        }

        if ($widgetKey->status !== WidgetKeyStatus::Active) {
            $this->logBlocked($widgetKey->tenant_id, null, $widgetKey, $origin, $referer, 'inactive_widget_key', $request);

            throw new WidgetGatewayDeniedException('Widget key is inactive.', 'inactive_widget_key');
        }

        $tenant = $widgetKey->tenant;

        if (! $tenant->allowsTenantAccess()) {
            $this->logBlocked($tenant->id, null, $widgetKey, $origin, $referer, 'organisation_unavailable', $request);

            throw new WidgetGatewayDeniedException('Organisation unavailable.', 'organisation_unavailable');
        }

        $site = $this->siteService->resolveForWidgetKey($widgetKey);
        $originDomain = $this->domainMatcher->canonicalHost($origin, $referer);

        if ($originDomain === null) {
            $this->logBlocked($tenant->id, $site->id, $widgetKey, $origin, $referer, 'origin_required', $request);

            throw new WidgetGatewayDeniedException('Origin required.', 'origin_required');
        }

        $crossTenantDomain = ! $this->originValidator->isAllowedLocalOrigin($origin)
            && $this->domainMatcher->originBelongsToAnotherTenant($site, $originDomain);

        if ($crossTenantDomain) {
            $this->accessLogger->log(
                TenantSiteAccessAction::Suspicious,
                $tenant->id,
                $site->id,
                $widgetKey,
                $origin,
                $referer,
                $originDomain,
                'origin_belongs_to_another_tenant',
                $request,
            );

            throw new WidgetGatewayDeniedException('Widget domain is not allowed.', 'domain_not_allowed');
        }

        if (! $this->domainMatcher->isAllowedForSite($site, $originDomain, $origin)) {
            $action = $site->verification_status->allowsWidgetUse()
                ? TenantSiteAccessAction::Blocked
                : TenantSiteAccessAction::Blocked;

            $this->accessLogger->log(
                $action,
                $tenant->id,
                $site->id,
                $widgetKey,
                $origin,
                $referer,
                $originDomain,
                'domain_not_verified_for_site',
                $request,
            );

            throw new WidgetGatewayDeniedException('Widget domain is not allowed.', 'domain_not_allowed');
        }

        $this->siteService->touchLastSeen($site, $originDomain);

        $this->accessLogger->log(
            TenantSiteAccessAction::Allowed,
            $tenant->id,
            $site->id,
            $widgetKey,
            $origin,
            $referer,
            $originDomain,
            null,
            $request,
        );

        return [
            'tenant' => $tenant,
            'widget_key' => $widgetKey,
            'tenant_site' => $site,
            'origin_domain' => $originDomain,
        ];
    }

    public function domainIsAllowed(Tenant $tenant, string $originDomain, ?string $fullOrigin = null): bool
    {
        return $this->domainMatcher->isAllowedForTenant($tenant, $originDomain, $fullOrigin);
    }

    public function domainIsAllowedForSite(TenantSite $site, string $originDomain, ?string $fullOrigin = null): bool
    {
        return $this->domainMatcher->isAllowedForSite($site, $originDomain, $fullOrigin);
    }

    private function logBlocked(
        ?int $tenantId,
        ?int $tenantSiteId,
        ?WidgetKey $widgetKey,
        ?string $origin,
        ?string $referer,
        string $reason,
        ?Request $request,
    ): void {
        $normalized = $this->domainMatcher->canonicalHost($origin, $referer);

        $this->accessLogger->log(
            TenantSiteAccessAction::Blocked,
            $tenantId,
            $tenantSiteId,
            $widgetKey,
            $origin,
            $referer,
            $normalized,
            $reason,
            $request,
        );
    }
}
