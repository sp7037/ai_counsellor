<?php

namespace App\Models;

use App\Enums\Tenancy\TenantStatus;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

#[Fillable([
    'uuid',
    'name',
    'slug',
    'legal_name',
    'email',
    'phone',
    'timezone',
    'locale',
    'status',
    'external_code',
    'activated_at',
    'suspended_at',
    'suspension_reason',
    'suspended_by',
    'archived_at',
    'archived_by',
    'archive_reason',
    'deleted_at',
    'deleted_by',
    'delete_reason',
    'original_slug',
    'original_email',
    'identifier_restore_conflict',
    'created_by',
])]
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant): void {
            if (empty($tenant->uuid)) {
                $tenant->uuid = (string) Str::uuid();
            }

            if (empty($tenant->status)) {
                $tenant->status = TenantStatus::Pending->value;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'activated_at' => 'datetime',
            'suspended_at' => 'datetime',
            'archived_at' => 'datetime',
            'deleted_at' => 'datetime',
            'identifier_restore_conflict' => 'boolean',
        ];
    }

    public function displayName(): string
    {
        if ($this->status === TenantStatus::Deleted) {
            return $this->name.' (Deleted)';
        }

        return $this->name;
    }

    public function displaySlug(): string
    {
        return $this->original_slug ?? $this->slug;
    }

    public function displayEmail(): ?string
    {
        return $this->original_email ?? $this->email;
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function allowsTenantAccess(): bool
    {
        return $this->status->allowsTenantAccess();
    }

    public function allowsWorkspaceEntry(): bool
    {
        return $this->status->allowsWorkspaceEntry();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function suspendedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }

    public function archivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function deletedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function isArchived(): bool
    {
        return $this->status === TenantStatus::Archived;
    }

    public function isDeleted(): bool
    {
        return $this->status === TenantStatus::Deleted;
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tenant_user')
            ->using(TenantMembership::class)
            ->withPivot(['id', 'role', 'status', 'is_owner', 'joined_at'])
            ->withTimestamps();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(TenantNote::class);
    }

    public function widgetSettings(): HasOne
    {
        return $this->hasOne(TenantWidgetSettings::class);
    }

    public function widgetKeys(): HasMany
    {
        return $this->hasMany(WidgetKey::class);
    }

    public function domains(): HasMany
    {
        return $this->hasMany(TenantDomain::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function settings(): HasOne
    {
        return $this->hasOne(TenantSettings::class);
    }

    public function officeHours(): HasMany
    {
        return $this->hasMany(TenantOfficeHour::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function courses(): HasMany
    {
        return $this->hasMany(Course::class);
    }

    public function institutions(): HasMany
    {
        return $this->hasMany(Institution::class);
    }

    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    public function aiConfig(): HasOne
    {
        return $this->hasOne(TenantAiConfig::class);
    }

    public function aiRuns(): HasMany
    {
        return $this->hasMany(AiRun::class);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    public function subscriptionPeriods(): HasMany
    {
        return $this->hasMany(SubscriptionPeriod::class);
    }

    public function offlinePayments(): HasMany
    {
        return $this->hasMany(OfflinePayment::class);
    }

    public function entitlementOverrides(): HasMany
    {
        return $this->hasMany(TenantEntitlementOverride::class);
    }

    public function sites(): HasMany
    {
        return $this->hasMany(TenantSite::class);
    }

    public function defaultSite(): HasOne
    {
        return $this->hasOne(TenantSite::class)->where('is_default', true);
    }
}
