<?php

namespace App\Policies;

use App\Models\Tenant;
use App\Models\TenantSite;
use App\Models\User;

class TenantSitePolicy
{
    public function viewAny(User $user, Tenant $tenant): bool
    {
        return $user->isPlatformSuperAdmin() || $user->hasActiveMembership($tenant);
    }

    public function view(User $user, TenantSite $site): bool
    {
        return $this->manageTenant($user, $site->tenant);
    }

    public function create(User $user, Tenant $tenant): bool
    {
        if ($user->isPlatformSuperAdmin()) {
            return true;
        }

        $role = $user->tenantRoleFor($tenant);

        return $role?->canManageWidget() ?? false;
    }

    public function update(User $user, TenantSite $site): bool
    {
        return $this->manage($user, $site);
    }

    public function verify(User $user, TenantSite $site): bool
    {
        return $user->isPlatformSuperAdmin() || $this->manage($user, $site);
    }

    public function suspend(User $user, TenantSite $site): bool
    {
        return $user->isPlatformSuperAdmin();
    }

    public function archive(User $user, TenantSite $site): bool
    {
        return $this->manage($user, $site) && ! $site->is_default;
    }

    private function manage(User $user, TenantSite $site): bool
    {
        if ($user->isPlatformSuperAdmin()) {
            return true;
        }

        $role = $user->tenantRoleFor($site->tenant);

        return $role?->canManageWidget() ?? false;
    }

    private function manageTenant(User $user, Tenant $tenant): bool
    {
        if ($user->isPlatformSuperAdmin()) {
            return true;
        }

        return $user->hasActiveMembership($tenant);
    }
}
