<?php

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;

class TenantKnowledgePolicy
{
    public function viewAny(User $user, Tenant $tenant): bool
    {
        return $user->isPlatformSuperAdmin() || $user->hasActiveMembership($tenant);
    }

    public function manage(User $user, Tenant $tenant): bool
    {
        if ($user->isPlatformSuperAdmin()) {
            return true;
        }

        $role = $user->tenantRoleFor($tenant);

        return $role?->canManageKnowledge() ?? false;
    }

    /** Inventory, health report, unanswered list, search debugger (read-only). */
    public function viewDiagnostics(User $user, Tenant $tenant): bool
    {
        return $this->viewAny($user, $tenant);
    }

    public function exportKnowledge(User $user, Tenant $tenant): bool
    {
        return $this->manage($user, $tenant);
    }

    public function manageAliases(User $user, Tenant $tenant): bool
    {
        return $this->manage($user, $tenant);
    }

    public function manageCounsellorSettings(User $user, Tenant $tenant): bool
    {
        return $this->manage($user, $tenant);
    }

    public function reviewUnansweredQuestions(User $user, Tenant $tenant): bool
    {
        return $this->manage($user, $tenant);
    }

    public function createDraftFromQuestion(User $user, Tenant $tenant): bool
    {
        return $this->manage($user, $tenant);
    }
}
