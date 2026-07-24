<?php

use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeDiagnosticsService;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-knowledge')] class extends Component {
    public Tenant $tenant;

    public string $siteId = '';

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewKnowledgeDiagnostics', $tenant);
        $this->tenant = $tenant;
    }

    public function with(): array
    {
        $siteId = $this->siteId !== '' ? (int) $this->siteId : null;
        if ($siteId !== null && ! $this->tenant->sites()->where('id', $siteId)->exists()) {
            $siteId = null;
        }

        return [
            'report' => app(KnowledgeDiagnosticsService::class)->healthReport($this->tenant, $siteId),
            'sites' => $this->tenant->sites()->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<x-slot:heading>Knowledge health — {{ $tenant->name }}</x-slot:heading>

<div class="space-y-4">
    <div>
        <label for="siteId" class="mb-1 block text-xs text-zinc-400">Site scope</label>
        <select id="siteId" wire:model.live="siteId" class="rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
            <option value="">All authorised sites</option>
            @foreach ($sites as $site)
                <option value="{{ $site->id }}">{{ $site->name }}</option>
            @endforeach
        </select>
    </div>

    <p class="text-sm text-zinc-400">This report is read-only. It does not modify knowledge records. Severities: warning, likely duplicate, possible conflict, confirmed structural error.</p>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ([
            'Published' => $report['total_published'],
            'Draft' => $report['draft_records'],
            'Archived' => $report['archived_records'],
            'Without aliases' => $report['without_aliases'],
            'Thin/empty answers' => $report['thin_or_empty_answers'],
            'Duplicate questions' => $report['duplicate_canonical_questions'],
            'Duplicate aliases' => $report['duplicate_normalised_aliases'],
            'Ambiguous aliases' => $report['ambiguous_aliases'],
            'Missing published version' => $report['missing_published_version'],
            'Stale records' => $report['stale_records'],
            'Unanswered questions' => $report['unanswered_question_count'],
            'Fallback despite matches' => $report['fallback_despite_possible_matches'],
        ] as $label => $value)
            <div class="rounded-lg border border-zinc-800 bg-zinc-900/40 p-4">
                <p class="text-xs uppercase tracking-wide text-zinc-500">{{ $label }}</p>
                <p class="mt-1 text-2xl text-white">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-lg border border-zinc-800 p-4">
            <h2 class="text-sm font-medium text-white">Fallback frequency</h2>
            <ul class="mt-2 space-y-1 text-sm text-zinc-300">
                @forelse ($report['fallback_frequency'] as $type => $count)
                    <li>{{ $type }}: {{ $count }}</li>
                @empty
                    <li class="text-zinc-500">No fallbacks recorded.</li>
                @endforelse
            </ul>
        </section>
        <section class="rounded-lg border border-zinc-800 p-4">
            <h2 class="text-sm font-medium text-white">Possible conflicts (same entity + field)</h2>
            <ul class="mt-2 space-y-2 text-sm text-zinc-300">
                @forelse ($report['severity']['conflicts'] as $issue)
                    <li>
                        <span class="rounded bg-amber-900/40 px-1.5 py-0.5 text-xs text-amber-100">{{ $issue['severity'] }}</span>
                        {{ $issue['summary'] ?? '' }}
                        <span class="text-zinc-500">({{ implode(', ', $issue['values'] ?? []) }})</span>
                    </li>
                @empty
                    <li class="text-zinc-500">No entity-scoped conflicts detected.</li>
                @endforelse
            </ul>
            <p class="mt-2 text-xs text-zinc-500">Different numbers alone are not treated as conflicts without shared entity and field context.</p>
        </section>
    </div>

    <section class="rounded-lg border border-zinc-800 p-4">
        <h2 class="text-sm font-medium text-white">Most requested signals</h2>
        <div class="mt-3 grid gap-4 md:grid-cols-3 text-sm text-zinc-300">
            <div>
                <h3 class="text-xs uppercase text-zinc-500">Entities</h3>
                <ul class="mt-1 space-y-1">
                    @foreach ($report['most_requested_entities'] as $row)
                        <li>{{ $row['label'] }} ({{ $row['count'] }})</li>
                    @endforeach
                </ul>
            </div>
            <div>
                <h3 class="text-xs uppercase text-zinc-500">Intents</h3>
                <ul class="mt-1 space-y-1">
                    @foreach ($report['most_requested_intents'] as $row)
                        <li>{{ $row['label'] }} ({{ $row['count'] }})</li>
                    @endforeach
                </ul>
            </div>
            <div>
                <h3 class="text-xs uppercase text-zinc-500">Locations</h3>
                <ul class="mt-1 space-y-1">
                    @foreach ($report['most_requested_locations'] as $row)
                        <li>{{ $row['label'] }} ({{ $row['count'] }})</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>
</div>
