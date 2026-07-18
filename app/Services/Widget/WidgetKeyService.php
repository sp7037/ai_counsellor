<?php

namespace App\Services\Widget;

use App\Enums\Audit\AuditAction;
use App\Enums\Widget\WidgetKeyStatus;
use App\Models\Tenant;
use App\Models\TenantSite;
use App\Models\User;
use App\Models\WidgetKey;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\TenantSiteBackfillService;
use App\Services\Tenancy\TenantSiteOwnershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WidgetKeyService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly TenantSiteBackfillService $siteBackfill,
        private readonly TenantSiteOwnershipService $siteOwnership,
    ) {}

    public function create(Tenant $tenant, string $name, User $actor, TenantSite|int|null $tenantSite = null): WidgetKey
    {
        return DB::transaction(function () use ($tenant, $name, $actor, $tenantSite): WidgetKey {
            $site = $tenantSite === null
                ? $this->siteBackfill->ensureDefaultSite($tenant)
                : $this->siteOwnership->resolve($tenant, $tenantSite);

            $key = $tenant->widgetKeys()->make([
                'tenant_site_id' => $site->id,
                'public_key' => $this->generatePublicKey(),
                'name' => $name,
                'status' => WidgetKeyStatus::Active->value,
                'created_by' => $actor->id,
            ]);
            $key->tenant()->associate($tenant);
            $this->ensureTenantOwnership($key, $tenant);
            $key->save();

            $this->auditLogger->log(
                AuditAction::WidgetKeyCreated,
                $key,
                $tenant->id,
                ['public_key' => $key->public_key, 'name' => $key->name],
                $actor,
            );

            return $key;
        });
    }

    public function ensureActiveForSite(Tenant $tenant, TenantSite $site, ?User $actor = null): WidgetKey
    {
        $this->siteOwnership->assertBelongsToTenant($tenant, $site);

        $existing = WidgetKey::query()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('tenant_site_id', $site->id)
            ->where('status', WidgetKeyStatus::Active->value)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $key = WidgetKey::query()->create([
            'tenant_id' => $tenant->id,
            'tenant_site_id' => $site->id,
            'public_key' => $this->generatePublicKey(),
            'name' => 'Default widget',
            'status' => WidgetKeyStatus::Active->value,
            'created_by' => $actor?->id,
        ]);

        $this->auditLogger->log(
            AuditAction::WidgetKeyCreated,
            $key,
            $tenant->id,
            ['public_key' => $key->public_key, 'name' => $key->name],
            $actor,
        );

        return $key;
    }

    public function rotate(WidgetKey $key, User $actor): WidgetKey
    {
        return DB::transaction(function () use ($key, $actor): WidgetKey {
            $before = ['public_key' => $key->public_key, 'status' => $key->status->value];

            $key->update([
                'status' => WidgetKeyStatus::Revoked->value,
                'revoked_at' => now(),
            ]);

            $replacement = $key->tenant->widgetKeys()->make([
                'tenant_site_id' => $key->tenant_site_id,
                'public_key' => $this->generatePublicKey(),
                'name' => $key->name,
                'status' => WidgetKeyStatus::Active->value,
                'last_rotated_at' => now(),
                'created_by' => $actor->id,
            ]);
            $replacement->tenant()->associate($key->tenant);
            $this->ensureTenantOwnership($replacement, $key->tenant);
            $replacement->save();

            $this->auditLogger->log(
                AuditAction::WidgetKeyRotated,
                $replacement,
                $key->tenant_id,
                [
                    'before' => $before,
                    'after' => ['public_key' => $replacement->public_key, 'status' => $replacement->status->value],
                    'revoked_key_uuid' => $key->uuid,
                ],
                $actor,
            );

            return $replacement;
        });
    }

    public function revoke(WidgetKey $key, User $actor): WidgetKey
    {
        return DB::transaction(function () use ($key, $actor): WidgetKey {
            $before = ['status' => $key->status->value];

            $key->update([
                'status' => WidgetKeyStatus::Revoked->value,
                'revoked_at' => now(),
            ]);

            $this->auditLogger->log(
                AuditAction::WidgetKeyRevoked,
                $key,
                $key->tenant_id,
                ['before' => $before, 'after' => ['status' => $key->status->value]],
                $actor,
            );

            return $key->fresh();
        });
    }

    private function ensureTenantOwnership(WidgetKey $key, Tenant $tenant): void
    {
        if ($key->tenant_id !== $tenant->id) {
            throw new \RuntimeException('Widget key must belong to the resolved tenant.');
        }

        if ($key->tenant_site_id === null) {
            throw new \RuntimeException('Widget key must belong to a tenant site.');
        }

        $this->siteOwnership->resolve($tenant, $key->tenant_site_id);
    }

    private function generatePublicKey(): string
    {
        do {
            $key = 'wk_'.Str::lower(Str::random(32));
        } while (WidgetKey::query()->where('public_key', $key)->exists());

        return $key;
    }
}
