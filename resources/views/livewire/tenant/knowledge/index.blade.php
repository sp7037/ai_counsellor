<?php

use App\Models\Tenant;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-knowledge')] class extends Component {
    public Tenant $tenant;

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewTenantKnowledge', $tenant);
        $this->tenant = $tenant;
    }
}; ?>

<x-slot:heading>Knowledge base — {{ $tenant->name }}</x-slot:heading>

<div class="rounded-lg border border-zinc-800 bg-zinc-900/50 p-6 text-sm text-zinc-300">
    <p class="text-white">Manage what your AI counsellor knows about your organisation.</p>
    <p class="mt-2 text-zinc-500">Use the tabs above for knowledge items, fees, eligibility rules, documents, course availability, and CSV import. The menu stays visible while you work.</p>
</div>
