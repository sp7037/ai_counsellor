<?php

namespace App\Listeners;

use App\Models\Tenant;
use App\Services\Tenancy\TenantContext;
use Livewire\Component;

class RestoreTenantContextForLivewire
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Component $component): void
    {
        if (! property_exists($component, 'tenant')) {
            return;
        }

        $tenant = $component->tenant;

        if (! $tenant instanceof Tenant) {
            return;
        }

        $user = auth()->user();

        if ($user === null) {
            return;
        }

        $this->tenantContext->resolveForUser($user, $tenant);
        $this->tenantContext->enforceIsolation();
    }
}
