<?php

namespace App\Models;

use App\Enums\Tenancy\TenantSiteDomainType;
use App\Enums\Tenancy\TenantSiteVerificationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantSiteDomain extends Model
{
    protected $fillable = [
        'tenant_site_id',
        'domain',
        'normalized_domain',
        'type',
        'verification_status',
        'verification_token',
        'verified_at',
        'last_seen_at',
        'last_blocked_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => TenantSiteDomainType::class,
            'verification_status' => TenantSiteVerificationStatus::class,
            'verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_blocked_at' => 'datetime',
        ];
    }

    public function isVerified(): bool
    {
        return $this->verification_status === TenantSiteVerificationStatus::Verified;
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(TenantSite::class, 'tenant_site_id');
    }
}
