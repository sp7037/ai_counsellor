<?php

use App\Models\KnowledgeAlias;
use App\Models\KnowledgeItem;
use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeAliasAdminService;
use Livewire\Attributes\Layout;
use Livewire\WithPagination;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-knowledge')] class extends Component {
    use WithPagination;

    public Tenant $tenant;

    public string $keyword = '';

    public string $statusFilter = '';

    public string $siteFilter = '';

    public string $localeFilter = '';

    public bool $showForm = false;

    public ?string $editingUuid = null;

    public string $alias = '';

    public string $canonicalLabel = '';

    public string $knowledgeItemId = '';

    public string $tenantSiteId = '';

    public string $locale = '';

    public string $priority = '100';

    public string $status = 'active';

    public string $normalisedPreview = '';

    public ?string $ambiguityWarning = null;

    public bool $retrievalWarning = false;

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewKnowledgeDiagnostics', $tenant);
        $this->tenant = $tenant;
    }

    public function updatedAlias(): void
    {
        $this->normalisedPreview = app(KnowledgeAliasAdminService::class)->normalizePreview($this->alias);
    }

    public function openCreate(): void
    {
        $this->authorize('manageKnowledgeAliases', $this->tenant);
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(string $uuid): void
    {
        $this->authorize('manageKnowledgeAliases', $this->tenant);
        $alias = KnowledgeAlias::query()->where('tenant_id', $this->tenant->id)->where('uuid', $uuid)->firstOrFail();
        $this->editingUuid = $alias->uuid;
        $this->alias = $alias->alias;
        $this->canonicalLabel = $alias->canonical_label;
        $this->knowledgeItemId = $alias->knowledge_item_id ? (string) $alias->knowledge_item_id : '';
        $this->tenantSiteId = $alias->tenant_site_id ? (string) $alias->tenant_site_id : '';
        $this->locale = (string) ($alias->locale ?? '');
        $this->priority = (string) $alias->priority;
        $this->status = $alias->status;
        $this->normalisedPreview = $alias->alias_normalized;
        $this->showForm = true;
        $this->retrievalWarning = true;
    }

    public function save(KnowledgeAliasAdminService $service): void
    {
        $this->authorize('manageKnowledgeAliases', $this->tenant);
        $this->retrievalWarning = true;

        $payload = [
            'alias' => $this->alias,
            'canonical_label' => $this->canonicalLabel,
            'knowledge_item_id' => $this->knowledgeItemId !== '' ? (int) $this->knowledgeItemId : null,
            'tenant_site_id' => $this->tenantSiteId !== '' ? (int) $this->tenantSiteId : null,
            'locale' => $this->locale,
            'priority' => (int) $this->priority,
            'status' => $this->status,
        ];

        if ($this->editingUuid) {
            $alias = KnowledgeAlias::query()->where('tenant_id', $this->tenant->id)->where('uuid', $this->editingUuid)->firstOrFail();
            $result = $service->update($this->tenant, $alias, $payload, auth()->user());
        } else {
            $result = $service->create($this->tenant, $payload, auth()->user());
        }

        $this->ambiguityWarning = $result['ambiguity_warning'];
        session()->flash('status', $this->editingUuid ? 'Alias updated.' : 'Alias created.');
        $this->resetForm();
        $this->showForm = false;
    }

    public function toggleStatus(string $uuid, KnowledgeAliasAdminService $service): void
    {
        $this->authorize('manageKnowledgeAliases', $this->tenant);
        $alias = KnowledgeAlias::query()->where('tenant_id', $this->tenant->id)->where('uuid', $uuid)->firstOrFail();
        $next = $alias->status === KnowledgeAlias::STATUS_ACTIVE
            ? KnowledgeAlias::STATUS_DISABLED
            : KnowledgeAlias::STATUS_ACTIVE;
        $service->setStatus($this->tenant, $alias, $next, auth()->user());
        session()->flash('status', 'Alias '.$next.'.');
    }

    public function deleteAlias(string $uuid, KnowledgeAliasAdminService $service): void
    {
        $this->authorize('manageKnowledgeAliases', $this->tenant);
        $alias = KnowledgeAlias::query()->where('tenant_id', $this->tenant->id)->where('uuid', $uuid)->firstOrFail();
        $service->delete($this->tenant, $alias, auth()->user());
        session()->flash('status', 'Alias deleted.');
    }

    public function resetForm(): void
    {
        $this->reset('editingUuid', 'alias', 'canonicalLabel', 'knowledgeItemId', 'tenantSiteId', 'locale', 'ambiguityWarning');
        $this->priority = '100';
        $this->status = 'active';
        $this->normalisedPreview = '';
        $this->retrievalWarning = false;
    }

    public function with(): array
    {
        return [
            'aliases' => app(KnowledgeAliasAdminService::class)->list($this->tenant, [
                'keyword' => $this->keyword,
                'status' => $this->statusFilter,
                'tenant_site_id' => $this->siteFilter !== '' ? (int) $this->siteFilter : null,
                'locale' => $this->localeFilter,
            ]),
            'sites' => $this->tenant->sites()->orderBy('name')->get(['id', 'name']),
            'items' => KnowledgeItem::query()
                ->where('tenant_id', $this->tenant->id)
                ->orderByDesc('updated_at')
                ->limit(200)
                ->get(['id', 'uuid', 'title', 'draft_title', 'tenant_site_id']),
        ];
    }
}; ?>

<x-slot:heading>Knowledge aliases — {{ $tenant->name }}</x-slot:heading>

<div class="space-y-4">
    @if (session('status'))
        <div class="rounded-md border border-emerald-800 bg-emerald-950/40 px-3 py-2 text-sm text-emerald-200" role="status">{{ session('status') }}</div>
    @endif
    @if ($ambiguityWarning)
        <div class="rounded-md border border-amber-800 bg-amber-950/40 px-3 py-2 text-sm text-amber-100" role="alert">{{ $ambiguityWarning }}</div>
    @endif

    <div class="flex flex-wrap items-end gap-3">
        <div>
            <label for="keyword" class="mb-1 block text-xs text-zinc-400">Search</label>
            <input id="keyword" wire:model.live.debounce.300ms="keyword" class="rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
        </div>
        <div>
            <label for="statusFilter" class="mb-1 block text-xs text-zinc-400">Status</label>
            <select id="statusFilter" wire:model.live="statusFilter" class="rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">All</option>
                <option value="active">Active</option>
                <option value="disabled">Disabled</option>
            </select>
        </div>
        <div>
            <label for="siteFilter" class="mb-1 block text-xs text-zinc-400">Site</label>
            <select id="siteFilter" wire:model.live="siteFilter" class="rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">All</option>
                @foreach ($sites as $site)
                    <option value="{{ $site->id }}">{{ $site->name }}</option>
                @endforeach
            </select>
        </div>
        @can('manageKnowledgeAliases', $tenant)
            <button type="button" wire:click="openCreate" class="rounded-md bg-sky-700 px-3 py-2 text-sm text-white hover:bg-sky-600">Add alias</button>
        @endcan
    </div>

    @if ($showForm)
        <form wire:submit="save" class="space-y-3 rounded-lg border border-zinc-800 bg-zinc-900/50 p-4">
            <p class="text-sm text-amber-200">Changing an alias may alter active widget retrieval immediately.</p>
            <div class="grid gap-3 md:grid-cols-2">
                <div>
                    <label for="alias" class="mb-1 block text-xs text-zinc-400">Alias text</label>
                    <input id="alias" wire:model.live="alias" required class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                    <p class="mt-1 text-xs text-zinc-500">Normalised preview: <span class="text-zinc-300">{{ $normalisedPreview ?: '—' }}</span></p>
                    @error('alias') <p class="mt-1 text-xs text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="canonicalLabel" class="mb-1 block text-xs text-zinc-400">Canonical label</label>
                    <input id="canonicalLabel" wire:model="canonicalLabel" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div>
                    <label for="knowledgeItemId" class="mb-1 block text-xs text-zinc-400">Linked knowledge item</label>
                    <select id="knowledgeItemId" wire:model="knowledgeItemId" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                        <option value="">None</option>
                        @foreach ($items as $item)
                            <option value="{{ $item->id }}">{{ $item->title ?: $item->draft_title ?: $item->uuid }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="tenantSiteId" class="mb-1 block text-xs text-zinc-400">Site (optional)</label>
                    <select id="tenantSiteId" wire:model="tenantSiteId" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                        <option value="">Tenant-wide</option>
                        @foreach ($sites as $site)
                            <option value="{{ $site->id }}">{{ $site->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="locale" class="mb-1 block text-xs text-zinc-400">Language</label>
                    <input id="locale" wire:model="locale" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div>
                    <label for="priority" class="mb-1 block text-xs text-zinc-400">Priority</label>
                    <input id="priority" type="number" wire:model="priority" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div>
                    <label for="status" class="mb-1 block text-xs text-zinc-400">Status</label>
                    <select id="status" wire:model="status" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                        <option value="active">Active</option>
                        <option value="disabled">Disabled</option>
                    </select>
                </div>
            </div>
            <div class="flex gap-2">
                <button type="submit" class="rounded-md bg-sky-700 px-3 py-2 text-sm text-white">Save</button>
                <button type="button" wire:click="$set('showForm', false)" class="rounded-md border border-zinc-700 px-3 py-2 text-sm text-zinc-300">Cancel</button>
            </div>
        </form>
    @endif

    <div class="overflow-x-auto rounded-lg border border-zinc-800">
        <table class="min-w-full divide-y divide-zinc-800 text-sm">
            <thead class="bg-zinc-900 text-xs uppercase text-zinc-500">
                <tr>
                    <th class="px-3 py-2 text-left">Alias</th>
                    <th class="px-3 py-2 text-left">Canonical</th>
                    <th class="px-3 py-2 text-left">Site</th>
                    <th class="px-3 py-2 text-left">Status</th>
                    <th class="px-3 py-2 text-left">Priority</th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-800 text-zinc-300">
                @forelse ($aliases as $row)
                    <tr>
                        <td class="px-3 py-2 text-white">{{ $row->alias }}<div class="text-xs text-zinc-500">{{ $row->alias_normalized }}</div></td>
                        <td class="px-3 py-2">{{ $row->canonical_label }}</td>
                        <td class="px-3 py-2">{{ $row->site?->name ?: 'All sites' }}</td>
                        <td class="px-3 py-2">{{ $row->status }}</td>
                        <td class="px-3 py-2">{{ $row->priority }}</td>
                        <td class="space-x-2 px-3 py-2 whitespace-nowrap">
                            @can('manageKnowledgeAliases', $tenant)
                                <button type="button" wire:click="edit('{{ $row->uuid }}')" class="text-sky-400 hover:underline">Edit</button>
                                <button type="button" wire:click="toggleStatus('{{ $row->uuid }}')" class="text-amber-300 hover:underline">{{ $row->status === 'active' ? 'Disable' : 'Enable' }}</button>
                                <button type="button" wire:click="deleteAlias('{{ $row->uuid }}')" wire:confirm="Delete this alias? This cannot be undone." class="text-red-400 hover:underline">Delete</button>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-3 py-8 text-center text-zinc-500">No aliases yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div>{{ $aliases->links() }}</div>
</div>
