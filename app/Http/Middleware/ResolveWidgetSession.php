<?php

namespace App\Http\Middleware;

use App\Services\Tenancy\TenantContext;
use App\Services\Widget\OriginValidator;
use App\Services\Widget\WidgetDomainMatcher;
use App\Services\Widget\WidgetSessionService;
use App\Services\Tenancy\TenantSiteOwnershipService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveWidgetSession
{
    public function __construct(
        private readonly WidgetSessionService $sessionService,
        private readonly TenantContext $tenantContext,
        private readonly OriginValidator $originValidator,
        private readonly WidgetDomainMatcher $domainMatcher,
        private readonly TenantSiteOwnershipService $siteOwnership,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->extractToken($request);

        if ($token === null) {
            return response()->json(['message' => 'Session token required.'], 401);
        }

        $session = $this->sessionService->findByToken($token);

        if ($session === null) {
            return response()->json(['message' => 'Invalid or expired session.'], 401);
        }

        $tenant = $session->tenant;

        if (! $tenant->allowsTenantAccess()) {
            return response()->json(['message' => 'Organisation unavailable.'], 403);
        }

        $origin = $request->headers->get('Origin');
        $referer = $request->headers->get('Referer');
        $originDomain = is_string($origin) && trim($origin) !== ''
            ? $this->originValidator->extractOriginHeaderDomain($origin)
            : ($request->isMethodSafe() ? $this->originValidator->extractRefererDomain($referer) : null);

        if ($originDomain === null || $session->tenant_site_id === null || $session->site === null) {
            return $this->denyContinuation();
        }

        try {
            $site = $this->siteOwnership->resolve($tenant, $session->site);
        } catch (\Throwable) {
            return $this->denyContinuation();
        }

        $canonicalOrigin = $this->originValidator->normalizeDomain($originDomain);
        $canonicalSessionOrigin = $this->originValidator->normalizeDomain((string) $session->origin_domain);

        if ($canonicalOrigin === ''
            || $canonicalSessionOrigin === ''
            || $canonicalOrigin !== $canonicalSessionOrigin
            || ! $this->domainMatcher->isAllowedForSite($site, $originDomain, $origin)) {
            return $this->denyContinuation();
        }

        $this->tenantContext->setFromWidgetGateway($tenant);
        $this->tenantContext->enforceIsolation();
        $this->sessionService->touch($session);

        $request->attributes->set('widget_session', $session->fresh());

        return $next($request);
    }

    private function denyContinuation(): Response
    {
        return response()->json(['message' => 'Widget request denied.'], 403);
    }

    private function extractToken(Request $request): ?string
    {
        $authorization = $request->bearerToken();

        if (is_string($authorization) && $authorization !== '') {
            return $authorization;
        }

        return null;
    }
}
