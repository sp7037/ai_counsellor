<?php

namespace App\Services\Tenancy;

use App\Enums\Tenancy\TenantSiteAccessAction;
use App\Models\TenantSiteAccessLog;
use App\Models\WidgetKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class TenantSiteAccessLogger
{
    public function log(
        TenantSiteAccessAction $action,
        ?int $tenantId = null,
        ?int $tenantSiteId = null,
        ?WidgetKey $widgetKey = null,
        ?string $origin = null,
        ?string $referer = null,
        ?string $normalizedDomain = null,
        ?string $reason = null,
        ?Request $request = null,
    ): void {
        if ($action !== TenantSiteAccessAction::Allowed && $this->shouldSkipRepeatedBlocked($normalizedDomain, $request)) {
            return;
        }

        TenantSiteAccessLog::query()->create([
            'tenant_id' => $tenantId,
            'tenant_site_id' => $tenantSiteId,
            'widget_key_id' => $widgetKey?->id,
            'origin' => $origin,
            'referer' => $referer,
            'normalized_domain' => $normalizedDomain,
            'action' => $action->value,
            'reason' => $reason,
            'ip' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'request_path' => $request?->path(),
            'created_at' => now(),
        ]);
    }

    private function shouldSkipRepeatedBlocked(?string $normalizedDomain, ?Request $request): bool
    {
        if ($normalizedDomain === null || $request === null) {
            return false;
        }

        $key = 'tenant_site_blocked:'.sha1($request->ip().':'.$normalizedDomain);
        $count = (int) Cache::increment($key);

        if ($count === 1) {
            Cache::put($key, 1, now()->addHour());
        }

        return $count > 20 && $count % 5 !== 0;
    }
}
