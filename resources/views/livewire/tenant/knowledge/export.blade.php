<?php

use App\Models\Tenant;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-knowledge')] class extends Component {
    public Tenant $tenant;

    public string $format = 'csv';

    public string $siteId = '';

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewKnowledgeDiagnostics', $tenant);
        $this->tenant = $tenant;
    }

    public function with(): array
    {
        return [
            'sites' => $this->tenant->sites()->orderBy('name')->get(['id', 'name']),
            'canExport' => auth()->user()?->can('exportTenantKnowledge', $this->tenant) ?? false,
        ];
    }
}; ?>

<x-slot:heading>Export knowledge — {{ $tenant->name }}</x-slot:heading>

<div class="space-y-4 max-w-xl">
    <p class="text-sm text-zinc-400">Exports contain only this tenant’s authorised records. Provider secrets, system prompts, embeddings and unrelated lead PII are excluded. Files are generated in private temporary storage.</p>

    @if ($canExport)
        <form method="GET" action="{{ route('tenant.knowledge.export.download', $tenant) }}" class="space-y-3 rounded-lg border border-zinc-800 bg-zinc-900/40 p-4">
            <div>
                <label for="format" class="mb-1 block text-xs text-zinc-400">Format</label>
                <select id="format" name="format" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                    <option value="csv">CSV (knowledge records)</option>
                    <option value="json">JSON</option>
                    <option value="zip">ZIP (multi-file bundle)</option>
                </select>
            </div>
            <div>
                <label for="tenant_site_id" class="mb-1 block text-xs text-zinc-400">Site filter</label>
                <select id="tenant_site_id" name="tenant_site_id" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                    <option value="">All authorised sites</option>
                    @foreach ($sites as $site)
                        <option value="{{ $site->id }}">{{ $site->name }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="rounded-md bg-sky-700 px-4 py-2 text-sm text-white hover:bg-sky-600">Download export</button>
        </form>
    @else
        <p class="rounded-md border border-zinc-800 px-3 py-2 text-sm text-zinc-500">You do not have permission to export knowledge.</p>
    @endif
</div>
