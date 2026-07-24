<?php

use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Knowledge\KnowledgeItemType;
use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeDiagnosticsService;
use Livewire\Attributes\Layout;
use Livewire\WithPagination;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-knowledge')] class extends Component {
    use WithPagination;

    public Tenant $tenant;

    public string $keyword = '';

    public string $type = '';

    public string $status = '';

    public string $publishedState = '';

    public string $siteId = '';

    public string $locale = '';

    public string $hasAliases = '';

    public bool $hasHealthIssues = false;

    public string $updatedFrom = '';

    public string $updatedTo = '';

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewKnowledgeDiagnostics', $tenant);
        $this->tenant = $tenant;
    }

    public function updatedKeyword(): void
    {
        $this->resetPage();
    }

    public function updatedType(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedSiteId(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $filters = [
            'keyword' => $this->keyword,
            'type' => $this->type,
            'status' => $this->status,
            'published_state' => $this->publishedState,
            'tenant_site_id' => $this->siteId !== '' ? (int) $this->siteId : null,
            'locale' => $this->locale,
            'has_aliases' => $this->hasAliases,
            'has_health_issues' => $this->hasHealthIssues,
            'updated_from' => $this->updatedFrom,
            'updated_to' => $this->updatedTo,
            'per_page' => 20,
        ];

        return [
            'rows' => app(KnowledgeDiagnosticsService::class)->inventory($this->tenant, $filters),
            'sites' => $this->tenant->sites()->orderBy('name')->get(['id', 'name']),
            'types' => KnowledgeItemType::cases(),
            'statuses' => KnowledgeItemStatus::cases(),
        ];
    }
}; ?>

<x-slot:heading>Knowledge inventory — {{ $tenant->name }}</x-slot:heading>

<div class="space-y-4">
    <form class="grid gap-3 rounded-lg border border-zinc-800 bg-zinc-900/40 p-4 md:grid-cols-3 lg:grid-cols-4" wire:submit.prevent="$refresh">
        <div>
            <label for="keyword" class="mb-1 block text-xs text-zinc-400">Keyword</label>
            <input id="keyword" type="search" wire:model.live.debounce.300ms="keyword" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
        </div>
        <div>
            <label for="type" class="mb-1 block text-xs text-zinc-400">Type</label>
            <select id="type" wire:model.live="type" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">All</option>
                @foreach ($types as $case)
                    <option value="{{ $case->value }}">{{ $case->label() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="status" class="mb-1 block text-xs text-zinc-400">Status</label>
            <select id="status" wire:model.live="status" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">All</option>
                @foreach ($statuses as $case)
                    <option value="{{ $case->value }}">{{ $case->value }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="siteId" class="mb-1 block text-xs text-zinc-400">Site</label>
            <select id="siteId" wire:model.live="siteId" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">All sites</option>
                @foreach ($sites as $site)
                    <option value="{{ $site->id }}">{{ $site->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="hasAliases" class="mb-1 block text-xs text-zinc-400">Aliases</label>
            <select id="hasAliases" wire:model.live="hasAliases" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">Any</option>
                <option value="yes">Has aliases</option>
                <option value="no">No aliases</option>
            </select>
        </div>
        <div>
            <label for="publishedState" class="mb-1 block text-xs text-zinc-400">Published state</label>
            <select id="publishedState" wire:model.live="publishedState" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">Any</option>
                <option value="published">Published</option>
                <option value="draft">Draft</option>
                <option value="archived">Archived</option>
            </select>
        </div>
        <div>
            <label for="locale" class="mb-1 block text-xs text-zinc-400">Language</label>
            <input id="locale" type="text" wire:model.live.debounce.300ms="locale" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" placeholder="en" />
        </div>
        <div class="flex items-end gap-2">
            <label class="inline-flex items-center gap-2 text-sm text-zinc-300">
                <input type="checkbox" wire:model.live="hasHealthIssues" class="rounded border-zinc-600" />
                Health issues only
            </label>
        </div>
        <div>
            <label for="updatedFrom" class="mb-1 block text-xs text-zinc-400">Updated from</label>
            <input id="updatedFrom" type="date" wire:model.live="updatedFrom" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
        </div>
        <div>
            <label for="updatedTo" class="mb-1 block text-xs text-zinc-400">Updated to</label>
            <input id="updatedTo" type="date" wire:model.live="updatedTo" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
        </div>
    </form>

    <div class="overflow-x-auto rounded-lg border border-zinc-800">
        <table class="min-w-full divide-y divide-zinc-800 text-left text-sm">
            <thead class="bg-zinc-900 text-xs uppercase text-zinc-500">
                <tr>
                    <th class="px-3 py-2">Title / question</th>
                    <th class="px-3 py-2">Type</th>
                    <th class="px-3 py-2">Site</th>
                    <th class="px-3 py-2">Status</th>
                    <th class="px-3 py-2">Lang</th>
                    <th class="px-3 py-2">Ver</th>
                    <th class="px-3 py-2">Aliases</th>
                    <th class="px-3 py-2">Updated</th>
                    <th class="px-3 py-2">Health</th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-800 text-zinc-300">
                @forelse ($rows as $row)
                    <tr>
                        <td class="max-w-xs px-3 py-2 break-words text-white">{{ $row['title'] ?: 'Untitled' }}</td>
                        <td class="px-3 py-2">{{ $row['category'] }}</td>
                        <td class="px-3 py-2">{{ $row['site_name'] ?: 'All sites' }}</td>
                        <td class="px-3 py-2">{{ $row['status'] }}</td>
                        <td class="px-3 py-2">{{ $row['locale'] }}</td>
                        <td class="px-3 py-2">{{ $row['published_version'] ?: '—' }}</td>
                        <td class="px-3 py-2">{{ $row['aliases_count'] }}</td>
                        <td class="px-3 py-2 whitespace-nowrap">{{ $row['updated_at'] ? \Illuminate\Support\Carbon::parse($row['updated_at'])->toDateString() : '—' }}</td>
                        <td class="px-3 py-2">
                            @if ($row['has_health_issues'])
                                <span class="rounded bg-amber-900/50 px-2 py-0.5 text-xs text-amber-200" title="{{ implode(', ', $row['health_warnings']) }}">Warning</span>
                            @else
                                <span class="text-zinc-600">OK</span>
                            @endif
                        </td>
                        <td class="px-3 py-2">
                            <a href="{{ route('tenant.knowledge.items', $tenant) }}?selected={{ $row['uuid'] }}" class="text-sky-400 hover:underline">Open</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="10" class="px-3 py-8 text-center text-zinc-500">No knowledge records match these filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $rows->links() }}</div>
</div>
