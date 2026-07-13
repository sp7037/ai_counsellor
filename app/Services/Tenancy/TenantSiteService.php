<?php

namespace App\Services\Tenancy;

use App\Enums\Audit\AuditAction;
use App\Enums\Tenancy\TenantSiteDomainType;
use App\Enums\Tenancy\TenantSiteStatus;
use App\Enums\Tenancy\TenantSiteType;
use App\Enums\Tenancy\TenantSiteVerificationStatus;
use App\Models\Tenant;
use App\Models\TenantSite;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenantSiteService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly TenantSiteLimitService $limits,
        private readonly TenantSiteDomainService $domains,
        private readonly TenantSiteBackfillService $backfill,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(Tenant $tenant, array $input, User $actor): TenantSite
    {
        $this->limits->assertCanCreateSite($tenant);

        return DB::transaction(function () use ($tenant, $input, $actor): TenantSite {
            $site = TenantSite::query()->create([
                'tenant_id' => $tenant->id,
                'name' => $input['name'],
                'type' => $input['type'] ?? TenantSiteType::Website->value,
                'primary_domain' => $input['primary_domain'] ?? null,
                'status' => TenantSiteStatus::PendingVerification->value,
                'verification_status' => TenantSiteVerificationStatus::Unverified->value,
                'verification_token' => $this->generateVerificationToken(),
                'notes' => $input['notes'] ?? null,
                'is_default' => false,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            if (! empty($input['primary_domain'])) {
                $this->domains->add($site, (string) $input['primary_domain'], $actor, primary: true);
            }

            foreach ($input['alias_domains'] ?? [] as $alias) {
                if (is_string($alias) && trim($alias) !== '') {
                    $this->domains->add($site, $alias, $actor, primary: false);
                }
            }

            $this->auditLogger->log(
                AuditAction::TenantSiteCreated,
                $site,
                $tenant->id,
                ['name' => $site->name, 'type' => $site->type->value],
                $actor,
            );

            return $site->fresh(['domains']);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(TenantSite $site, array $input, User $actor): TenantSite
    {
        return DB::transaction(function () use ($site, $input, $actor): TenantSite {
            $site->update([
                'name' => $input['name'] ?? $site->name,
                'type' => $input['type'] ?? $site->type->value,
                'notes' => $input['notes'] ?? $site->notes,
                'updated_by' => $actor->id,
            ]);

            $this->auditLogger->log(
                AuditAction::TenantSiteUpdated,
                $site,
                $site->tenant_id,
                ['name' => $site->name],
                $actor,
            );

            return $site->fresh(['domains']);
        });
    }

    public function suspend(TenantSite $site, User $actor, ?string $reason = null): TenantSite
    {
        if ($site->is_default) {
            throw ValidationException::withMessages([
                'site' => 'The default site cannot be suspended.',
            ]);
        }

        return DB::transaction(function () use ($site, $actor, $reason): TenantSite {
            $site->update([
                'status' => TenantSiteStatus::Suspended->value,
                'updated_by' => $actor->id,
            ]);

            $this->auditLogger->log(
                AuditAction::TenantSiteSuspended,
                $site,
                $site->tenant_id,
                ['reason' => $reason],
                $actor,
            );

            return $site->fresh();
        });
    }

    public function archive(TenantSite $site, User $actor): TenantSite
    {
        if ($site->is_default) {
            throw ValidationException::withMessages([
                'site' => 'The default site cannot be archived.',
            ]);
        }

        return DB::transaction(function () use ($site, $actor): TenantSite {
            $site->update([
                'status' => TenantSiteStatus::Archived->value,
                'updated_by' => $actor->id,
            ]);

            $this->auditLogger->log(
                AuditAction::TenantSiteArchived,
                $site,
                $site->tenant_id,
                [],
                $actor,
            );

            return $site->fresh();
        });
    }

    public function resolveForWidgetKey(\App\Models\WidgetKey $widgetKey): TenantSite
    {
        if ($widgetKey->tenant_site_id !== null) {
            $site = TenantSite::query()
                ->withoutGlobalScopes()
                ->where('tenant_id', $widgetKey->tenant_id)
                ->find($widgetKey->tenant_site_id);

            if ($site !== null) {
                return $site;
            }
        }

        return $this->backfill->ensureDefaultSite($widgetKey->tenant);
    }

    public function touchLastSeen(TenantSite $site, ?string $normalizedDomain = null): void
    {
        $site->update(['last_seen_at' => now()]);

        if ($normalizedDomain !== null) {
            $site->domains()
                ->where('normalized_domain', $normalizedDomain)
                ->update(['last_seen_at' => now()]);
        }
    }

    public function generateVerificationToken(): string
    {
        return 'site_verify_'.Str::lower(Str::random(32));
    }
}
