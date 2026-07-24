<?php

namespace App\Models;

use App\Enums\Tenancy\TenantSiteStatus;
use App\Enums\Tenancy\TenantSiteType;
use App\Enums\Tenancy\TenantSiteVerificationStatus;
use App\Enums\Tenancy\TenantSiteVerificationMethod;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

#[Fillable([
    'uuid',
    'tenant_id',
    'name',
    'type',
    'primary_domain',
    'status',
    'verification_status',
    'verification_method',
    'verification_token',
    'verified_at',
    'allowed_origins',
    'allowed_paths',
    'notes',
    'metadata',
    'is_default',
    'last_seen_at',
    'created_by',
    'updated_by',
])]
class TenantSite extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (TenantSite $site): void {
            if (empty($site->uuid)) {
                $site->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'type' => TenantSiteType::class,
            'status' => TenantSiteStatus::class,
            'verification_status' => TenantSiteVerificationStatus::class,
            'verification_method' => TenantSiteVerificationMethod::class,
            'allowed_origins' => 'array',
            'allowed_paths' => 'array',
            'metadata' => 'array',
            'is_default' => 'boolean',
            'verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function allowsWidgetUse(): bool
    {
        return $this->status->allowsWidgetUse()
            && $this->verification_status->allowsWidgetUse();
    }

    public function countsTowardSiteLimit(): bool
    {
        return $this->status->countsTowardSiteLimit();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(TenantSiteDomain::class);
    }

    public function widgetKeys(): HasMany
    {
        return $this->hasMany(WidgetKey::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    public function counsellors(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tenant_site_users')
            ->withTimestamps();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
