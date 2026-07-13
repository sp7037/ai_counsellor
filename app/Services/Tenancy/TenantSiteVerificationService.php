<?php

namespace App\Services\Tenancy;

use App\Enums\Audit\AuditAction;
use App\Enums\Tenancy\TenantSiteStatus;
use App\Enums\Tenancy\TenantSiteVerificationMethod;
use App\Enums\Tenancy\TenantSiteVerificationStatus;
use App\Models\TenantSite;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

class TenantSiteVerificationService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly TenantSiteDomainService $domains,
    ) {}

    public function approveManually(TenantSite $site, User $actor): TenantSite
    {
        return DB::transaction(function () use ($site, $actor): TenantSite {
            $site->update([
                'verification_status' => TenantSiteVerificationStatus::Verified->value,
                'verification_method' => TenantSiteVerificationMethod::ManualAdmin->value,
                'verified_at' => now(),
                'status' => TenantSiteStatus::Active->value,
                'updated_by' => $actor->id,
            ]);

            foreach ($site->domains as $domain) {
                if (! $domain->isVerified()) {
                    $this->domains->verify($domain, $actor);
                }
            }

            $this->auditLogger->log(
                AuditAction::TenantSiteVerified,
                $site,
                $site->tenant_id,
                ['method' => TenantSiteVerificationMethod::ManualAdmin->value],
                $actor,
            );

            return $site->fresh(['domains']);
        });
    }

    public function regenerateToken(TenantSite $site, User $actor): TenantSite
    {
        $site->update([
            'verification_token' => 'site_verify_'.str()->lower(str()->random(32)),
            'verification_status' => TenantSiteVerificationStatus::Pending->value,
            'updated_by' => $actor->id,
        ]);

        return $site->fresh();
    }
}
