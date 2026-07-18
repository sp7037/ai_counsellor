<?php

use App\Enums\Knowledge\KnowledgeItemStatus;
use App\Enums\Knowledge\KnowledgeItemType;
use App\Models\KnowledgeItem;
use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeItemService;
use Livewire\Attributes\Layout;
use Livewire\WithPagination;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-knowledge')] class extends Component {
    use WithPagination;

    public Tenant $tenant;

    public string $type = 'faq';

    public string $title = '';

    public string $body = '';

    public string $search = '';

    public string $statusFilter = '';

    public ?string $selectedUuid = null;

    public string $editTitle = '';

    public string $editBody = '';

    public bool $showCreateForm = false;

    /** @var array<int, string> */
    public array $selectedForBulk = [];

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewAny', [KnowledgeItem::class, $tenant]);
        $this->tenant = $tenant;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $term = trim($this->search);

        $items = KnowledgeItem::query()
            ->where('tenant_id', $this->tenant->id)
            ->when($term !== '', function ($query) use ($term): void {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
                $query->where(function ($inner) use ($like): void {
                    $inner->where('title', 'like', $like)
                        ->orWhere('draft_title', 'like', $like)
                        ->orWhere('draft_body', 'like', $like);
                });
            })
            ->when($this->statusFilter !== '', fn ($query) => $query->where('status', $this->statusFilter))
            ->orderByDesc('updated_at')
            ->paginate(20);

        return [
            'items' => $items,
            'types' => KnowledgeItemType::cases(),
            'statuses' => KnowledgeItemStatus::cases(),
            'selected' => $this->selectedUuid
                ? KnowledgeItem::query()
                    ->where('tenant_id', $this->tenant->id)
                    ->where('uuid', $this->selectedUuid)
                    ->with('versions')
                    ->first()
                : null,
        ];
    }

    public function openCreate(): void
    {
        $this->showCreateForm = true;
        $this->reset('selectedUuid', 'editTitle', 'editBody');
    }

    public function closeCreate(): void
    {
        $this->showCreateForm = false;
        $this->reset('title', 'body');
    }

    public function create(KnowledgeItemService $service): void
    {
        $this->authorize('create', [KnowledgeItem::class, $this->tenant]);
        $validated = $this->validate([
            'type' => ['required', 'string'],
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:20000'],
        ]);

        $item = $service->createDraft($this->tenant, $validated, auth()->user());
        $this->showCreateForm = false;
        $this->reset('title', 'body');
        $this->resetPage();
        $this->select($item->uuid);
    }

    public function select(string $uuid): void
    {
        $item = KnowledgeItem::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('uuid', $uuid)
            ->with('currentVersion')
            ->first();

        if ($item === null) {
            abort(404);
        }

        $this->authorize('view', $item);
        $this->showCreateForm = false;
        $this->selectedUuid = $uuid;
        $this->editTitle = $item->draft_title ?? $item->title;
        $this->editBody = $item->draft_body
            ?? $item->currentVersion?->body
            ?? '';
        $this->type = $item->type->value;
    }

    public function deselect(): void
    {
        $this->reset('selectedUuid', 'editTitle', 'editBody');
    }

    public function saveDraft(KnowledgeItemService $service): void
    {
        $item = $this->findItemOrAbort($this->selectedUuid);
        $this->authorize('update', $item);
        $this->validate([
            'editTitle' => ['required', 'string', 'max:200'],
            'editBody' => ['required', 'string', 'max:20000'],
        ]);
        $service->updateDraft($item, [
            'draft_title' => $this->editTitle,
            'draft_body' => $this->editBody,
        ], auth()->user());
    }

    public function publish(KnowledgeItemService $service): void
    {
        $item = $this->findItemOrAbort($this->selectedUuid);
        $this->authorize('publish', $item);
        $service->publish($item, auth()->user());
    }

    public function publishItem(string $uuid, KnowledgeItemService $service): void
    {
        $item = $this->findItemOrAbort($uuid);
        $this->authorize('publish', $item);
        $service->publish($item, auth()->user());

        if ($this->selectedUuid === $uuid) {
            $fresh = $item->fresh();
            $this->editTitle = $fresh->draft_title ?? $fresh->title;
            $this->editBody = $fresh->draft_body ?? '';
        }
    }

    public function archive(KnowledgeItemService $service): void
    {
        $item = $this->findItemOrAbort($this->selectedUuid);
        $this->authorize('archive', $item);
        $service->archive($item, auth()->user());
    }

    public function deleteItem(string $uuid, KnowledgeItemService $service): void
    {
        $item = $this->findItemOrAbort($uuid);
        $this->authorize('delete', $item);
        $service->deleteItem($item, auth()->user());

        $this->selectedForBulk = array_values(array_filter(
            $this->selectedForBulk,
            fn (string $selectedUuid): bool => $selectedUuid !== $uuid,
        ));

        if ($this->selectedUuid === $uuid) {
            $this->reset('selectedUuid', 'editTitle', 'editBody');
        }
    }

    private function findItemOrAbort(string $uuid): KnowledgeItem
    {
        $item = KnowledgeItem::query()->where('uuid', $uuid)->first();

        if ($item === null) {
            abort(404);
        }

        return $item;
    }

    public function bulkDeleteSelected(KnowledgeItemService $service): void
    {
        if ($this->selectedForBulk === []) {
            return;
        }

        $deleted = 0;

        foreach ($this->selectedForBulk as $uuid) {
            $item = KnowledgeItem::query()
                ->where('tenant_id', $this->tenant->id)
                ->where('uuid', $uuid)
                ->first();

            if ($item === null) {
                continue;
            }

            if (! auth()->user()->can('delete', $item)) {
                continue;
            }

            $service->deleteItem($item, auth()->user());
            $deleted++;

            if ($this->selectedUuid === $uuid) {
                $this->reset('selectedUuid', 'editTitle', 'editBody');
            }
        }

        $this->selectedForBulk = [];

        if ($deleted > 0) {
            session()->flash('knowledge_notice', "{$deleted} item(s) deleted.");
        }
    }

    public function clearBulkSelection(): void
    {
        $this->selectedForBulk = [];
    }
}; ?>

<x-slot:heading>Knowledge items</x-slot:heading>

<div class="grid gap-5">
    @if (session('knowledge_notice'))
        <div class="rounded-lg border border-emerald-800 bg-emerald-950/40 px-4 py-3 text-sm text-emerald-100">
            {{ session('knowledge_notice') }}
        </div>
    @endif

    <div class="flex flex-col gap-3 rounded-lg border border-zinc-800 bg-zinc-900/40 p-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <p class="text-sm text-zinc-300">Manage FAQs and knowledge entries used by your AI assistant.</p>
            <p class="mt-1 text-xs text-zinc-500">Bulk upload CSV from the Import tab. Only <strong class="text-zinc-400">Published</strong> items are used in chat.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button href="{{ route('tenant.knowledge.import', $tenant) }}" wire:navigate size="sm" variant="ghost">
                Import CSV
            </flux:button>
            @can('create', [App\Models\KnowledgeItem::class, $tenant])
                <flux:button wire:click="openCreate" size="sm" variant="primary">New item</flux:button>
            @endcan
        </div>
    </div>

    @if ($showCreateForm && auth()->user()->can('create', [App\Models\KnowledgeItem::class, $tenant]))
        <form wire:submit="create" class="grid gap-3 rounded-lg border border-zinc-700 bg-zinc-900/60 p-4">
            <div class="flex items-center justify-between gap-3">
                <flux:heading size="sm">Create knowledge item</flux:heading>
                <flux:button type="button" wire:click="closeCreate" size="sm" variant="ghost">Cancel</flux:button>
            </div>
            <flux:select wire:model="type" label="Type">
                @foreach ($types as $typeCase)
                    <option value="{{ $typeCase->value }}">{{ $typeCase->label() }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="title" label="Title / question" required />
            <flux:textarea wire:model="body" label="Answer / content" rows="6" required />
            <flux:button type="submit" variant="primary">Create draft</flux:button>
        </form>
    @endif

    <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
        <flux:input
            wire:model.live.debounce.300ms="search"
            type="search"
            placeholder="Search title or content"
            class="flex-1"
        />
        <flux:select wire:model.live="statusFilter" class="sm:w-44">
            <option value="">All statuses</option>
            @foreach ($statuses as $statusCase)
                <option value="{{ $statusCase->value }}">{{ $statusCase->label() }}</option>
            @endforeach
        </flux:select>
    </div>

    @if ($selectedForBulk !== [])
        <div class="flex flex-wrap items-center gap-2 rounded-lg border border-amber-800/60 bg-amber-950/30 px-4 py-2 text-sm">
            <span class="text-amber-100">{{ count($selectedForBulk) }} selected</span>
            @can('create', [App\Models\KnowledgeItem::class, $tenant])
                <flux:button
                    wire:click="bulkDeleteSelected"
                    wire:confirm="Delete all selected items permanently? This cannot be undone."
                    size="sm"
                    variant="danger"
                >Delete selected</flux:button>
            @endcan
            <flux:button wire:click="clearBulkSelection" size="sm" variant="ghost">Clear selection</flux:button>
        </div>
    @endif

    <div class="overflow-hidden rounded-lg border border-zinc-800">
        <table class="min-w-full divide-y divide-zinc-800 text-sm">
            <thead class="bg-zinc-900/80 text-left text-xs uppercase tracking-wide text-zinc-500">
                <tr>
                    <th class="px-3 py-2 w-10"></th>
                    <th class="px-3 py-2 w-12">#</th>
                    <th class="px-3 py-2">Title</th>
                    <th class="px-3 py-2 hidden sm:table-cell w-28">Type</th>
                    <th class="px-3 py-2 w-28">Status</th>
                    <th class="px-3 py-2 w-44 text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-800/80 bg-zinc-950/40">
                @forelse ($items as $item)
                    @php
                        $rowNumber = ($items->firstItem() ?? 1) + $loop->index;
                        $statusBadge = match ($item->status) {
                            KnowledgeItemStatus::Published => 'bg-emerald-500/15 text-emerald-300',
                            KnowledgeItemStatus::Archived => 'bg-zinc-600/25 text-zinc-300',
                            default => 'bg-amber-500/15 text-amber-300',
                        };
                        $isSelected = $selectedUuid === $item->uuid;
                    @endphp
                    <tr @class(['bg-zinc-900/50' => $isSelected])>
                        <td class="px-3 py-2 align-top">
                            @can('delete', $item)
                                <input
                                    type="checkbox"
                                    wire:model="selectedForBulk"
                                    value="{{ $item->uuid }}"
                                    class="rounded border-zinc-600 bg-zinc-900"
                                    aria-label="Select {{ $item->title }}"
                                />
                            @endcan
                        </td>
                        <td class="px-3 py-2 align-top text-zinc-500">{{ $rowNumber }}</td>
                        <td class="px-3 py-2 align-top">
                            <div class="font-medium text-white line-clamp-2">{{ $item->title }}</div>
                            <div class="mt-0.5 text-xs text-zinc-500 sm:hidden">{{ $item->type->label() }}</div>
                        </td>
                        <td class="px-3 py-2 align-top hidden sm:table-cell text-zinc-400">{{ $item->type->label() }}</td>
                        <td class="px-3 py-2 align-top">
                            <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $statusBadge }}">
                                {{ $item->status->label() }}
                            </span>
                        </td>
                        <td class="px-3 py-2 align-top">
                            <div class="flex flex-wrap justify-end gap-1">
                                @can('update', $item)
                                    <flux:button wire:click="select('{{ $item->uuid }}')" size="sm" variant="ghost">
                                        {{ $isSelected ? 'Editing' : 'Edit' }}
                                    </flux:button>
                                @else
                                    @can('view', $item)
                                        <flux:button wire:click="select('{{ $item->uuid }}')" size="sm" variant="ghost">View</flux:button>
                                    @endcan
                                @endcan
                                @if (in_array($item->status, [KnowledgeItemStatus::Draft, KnowledgeItemStatus::UnderReview], true))
                                    @can('publish', $item)
                                        <flux:button wire:click="publishItem('{{ $item->uuid }}')" wire:confirm="Publish this item for the AI assistant?" size="sm" variant="primary">Publish</flux:button>
                                    @endcan
                                @endif
                                @can('delete', $item)
                                    <flux:button wire:click="deleteItem('{{ $item->uuid }}')" wire:confirm="Delete this item permanently?" size="sm" variant="danger">Delete</flux:button>
                                @endcan
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-8 text-center text-zinc-500">
                            {{ trim($search) !== '' || $statusFilter !== '' ? 'No knowledge items match your filters.' : 'No knowledge items yet. Import a CSV or create your first item.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($items->hasPages())
        <div>{{ $items->links() }}</div>
    @endif

    @if ($selected)
        @can('update', $selected)
            <div wire:key="edit-{{ $selected->uuid }}" class="grid gap-3 rounded-lg border border-zinc-600 bg-zinc-900/60 p-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <flux:heading size="sm">Edit — {{ $selected->title }} ({{ $selected->status->label() }})</flux:heading>
                    <flux:button wire:click="deselect" size="sm" variant="ghost">Close editor</flux:button>
                </div>
                @if ($selected->status !== KnowledgeItemStatus::Archived)
                    <flux:select wire:model="type" label="Type" disabled>
                        @foreach ($types as $typeCase)
                            <option value="{{ $typeCase->value }}">{{ $typeCase->label() }}</option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="editTitle" label="Title / question" required />
                    <flux:textarea wire:model="editBody" label="Answer / content" rows="10" required />
                    <div class="flex flex-wrap gap-2">
                        <flux:button wire:click="saveDraft" variant="primary">Save changes</flux:button>
                        @if (in_array($selected->status, [KnowledgeItemStatus::Draft, KnowledgeItemStatus::UnderReview], true))
                            <flux:button wire:click="publish" wire:confirm="Publish this content so the assistant can use it?">Publish</flux:button>
                        @endif
                        @if ($selected->status === KnowledgeItemStatus::Published)
                            <flux:button wire:click="publish" wire:confirm="Publish a new version of this content?">Republish</flux:button>
                            <flux:button wire:click="archive" wire:confirm="Archive this item?" variant="ghost">Archive</flux:button>
                        @endif
                        <flux:button wire:click="deleteItem('{{ $selected->uuid }}')" wire:confirm="Delete this item permanently?" variant="danger">Delete</flux:button>
                    </div>
                    @if ($selected->versions->isNotEmpty())
                        <div class="text-sm text-zinc-400">
                            <div class="font-medium text-zinc-300">Version history</div>
                            <ul class="mt-2 list-disc pl-5">
                                @foreach ($selected->versions->sortByDesc('version_number') as $version)
                                    <li>v{{ $version->version_number }} — {{ $version->published_at?->toDayDateTimeString() }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                @else
                    <p class="text-zinc-500">This item is archived and cannot be edited.</p>
                @endif
            </div>
        @endcan
    @endif
</div>
