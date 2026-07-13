<?php

use App\Models\Tenant;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-configuration')] class extends Component {
    public Tenant $tenant;

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewTenantConfiguration', $tenant);
        $this->tenant = $tenant;
    }
}; ?>

<x-slot:heading>Configuration — {{ $tenant->name }}</x-slot:heading>

<div class="rounded-lg border border-zinc-800 bg-zinc-900/50 p-6 text-sm text-zinc-300">
    <p class="text-white">Choose a section from the configuration menu to update your organisation settings.</p>
    <p class="mt-2 text-zinc-500">Branding, catalogue items, office hours, sites, and widget settings are grouped here. The menu stays visible while you work.</p>
</div>
