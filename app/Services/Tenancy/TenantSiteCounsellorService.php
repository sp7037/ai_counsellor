<?php

namespace App\Services\Tenancy;

use App\Enums\Tenancy\MembershipStatus;
use App\Enums\Tenancy\TenantRole;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\TenantSite;
use App\Models\TenantSiteUser;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TenantSiteCounsellorService
{
    /**
     * Counsellors without any site assignment retain full tenant visibility (backward compatible).
     * Once any site assignment exists for the tenant, scoped counsellors only see assigned sites.
     */
    public function tenantUsesSiteCounsellorScoping(Tenant $tenant): bool
    {
        return TenantSiteUser::query()
            ->where('tenant_id', $tenant->id)
            ->exists();
    }

    public function hasSiteAssignments(Tenant $tenant, User $counsellor): bool
    {
        return $this->assignedSiteIdsForCounsellor($tenant, $counsellor)->isNotEmpty();
    }

    public function assign(TenantSite $site, User $counsellor, User $actor): void
    {
        $this->assertActiveCounsellor($site->tenant, $counsellor);

        TenantSiteUser::query()->firstOrCreate([
            'tenant_id' => $site->tenant_id,
            'tenant_site_id' => $site->id,
            'user_id' => $counsellor->id,
        ]);
    }

    public function unassign(TenantSite $site, User $counsellor): void
    {
        TenantSiteUser::query()
            ->where('tenant_site_id', $site->id)
            ->where('user_id', $counsellor->id)
            ->delete();
    }

    /**
     * @return Collection<int, int>
     */
    public function assignedSiteIdsForCounsellor(Tenant $tenant, User $counsellor): Collection
    {
        return TenantSiteUser::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $counsellor->id)
            ->pluck('tenant_site_id');
    }

    public function counsellorCanAccessSite(Tenant $tenant, User $user, ?int $tenantSiteId): bool
    {
        if ($tenantSiteId === null) {
            return true;
        }

        if ($this->isTenantAdmin($tenant, $user)) {
            return true;
        }

        if (! $this->tenantUsesSiteCounsellorScoping($tenant)) {
            return true;
        }

        if (! $this->hasSiteAssignments($tenant, $user)) {
            return true;
        }

        return TenantSiteUser::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('tenant_site_id', $tenantSiteId)
            ->exists();
    }

    public function isTenantAdmin(Tenant $tenant, User $user): bool
    {
        $membership = TenantMembership::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->first();

        return $membership !== null && in_array($membership->role, [TenantRole::Owner, TenantRole::Admin], true);
    }

    /**
     * @return Collection<int, User>
     */
    public function assignableCounsellorsForLead(Lead $lead): Collection
    {
        $lead->loadMissing('tenant');
        $tenant = $lead->tenant;
        $staffIds = TenantMembership::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', TenantRole::Staff->value)
            ->where('status', MembershipStatus::Active->value)
            ->pluck('user_id');

        $staff = User::query()->whereIn('id', $staffIds)->orderBy('name')->get();

        if (! $this->tenantUsesSiteCounsellorScoping($tenant) || $lead->tenant_site_id === null) {
            return $staff;
        }

        $eligibleIds = TenantSiteUser::query()
            ->where('tenant_id', $tenant->id)
            ->where('tenant_site_id', $lead->tenant_site_id)
            ->pluck('user_id');

        return $staff->whereIn('id', $eligibleIds->all())->values();
    }

    public function assertCounsellorEligibleForLead(Lead $lead, User $counsellor): void
    {
        if ($this->assignableCounsellorsForLead($lead)->doesntContain('id', $counsellor->id)) {
            throw ValidationException::withMessages([
                'assigned_to' => 'This counsellor is not assigned to the lead\'s website or app.',
            ]);
        }
    }

    /**
     * @return Collection<int, User>
     */
    public function eligibleCounsellorsForSite(TenantSite $site): Collection
    {
        return User::query()
            ->whereIn('id', TenantSiteUser::query()
                ->where('tenant_site_id', $site->id)
                ->pluck('user_id'))
            ->get();
    }

    private function assertActiveCounsellor(Tenant $tenant, User $counsellor): void
    {
        $membership = TenantMembership::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $counsellor->id)
            ->first();

        if ($membership === null || $membership->role !== TenantRole::Staff) {
            throw ValidationException::withMessages([
                'counsellor' => 'Selected user is not an active counsellor.',
            ]);
        }
    }
}
