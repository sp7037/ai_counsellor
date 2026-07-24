<?php

use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeDiagnosticsService;
use App\Services\Knowledge\UnansweredQuestionReviewService;
use Livewire\Attributes\Layout;
use Livewire\WithPagination;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-knowledge')] class extends Component {
    use WithPagination;

    public Tenant $tenant;

    public string $siteId = '';

    public string $reviewStatus = 'pending';

    public string $draftAnswer = '';

    public string $aliasText = '';

    public string $linkItemUuid = '';

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewKnowledgeDiagnostics', $tenant);
        $this->tenant = $tenant;
    }

    public function markReviewed(string $uuid, UnansweredQuestionReviewService $service): void
    {
        $this->authorize('reviewUnansweredQuestions', $this->tenant);
        $service->markReviewed($this->tenant, $uuid, auth()->user());
        session()->flash('status', 'Marked reviewed.');
    }

    public function markNotKnowledge(string $uuid, UnansweredQuestionReviewService $service): void
    {
        $this->authorize('reviewUnansweredQuestions', $this->tenant);
        $service->markNotKnowledgeIssue($this->tenant, $uuid, auth()->user());
        session()->flash('status', 'Marked as not a knowledge issue.');
    }

    public function dismiss(string $uuid, UnansweredQuestionReviewService $service): void
    {
        $this->authorize('reviewUnansweredQuestions', $this->tenant);
        $service->dismissDuplicate($this->tenant, $uuid, auth()->user());
        session()->flash('status', 'Dismissed.');
    }

    public function reopen(string $uuid, UnansweredQuestionReviewService $service): void
    {
        $this->authorize('reviewUnansweredQuestions', $this->tenant);
        $service->reopen($this->tenant, $uuid, auth()->user());
        session()->flash('status', 'Reopened.');
    }

    public function createDraft(string $uuid, string $question, UnansweredQuestionReviewService $service): void
    {
        $this->authorize('createDraftFromQuestion', $this->tenant);
        $item = $service->createDraftFaqFromQuestion(
            $this->tenant,
            $uuid,
            $question,
            $this->draftAnswer,
            auth()->user(),
            $this->siteId !== '' ? (int) $this->siteId : null,
        );
        $this->draftAnswer = '';
        session()->flash('status', 'Draft FAQ created (not published): '.$item->uuid);
    }

    public function linkItem(string $uuid, UnansweredQuestionReviewService $service): void
    {
        $this->authorize('reviewUnansweredQuestions', $this->tenant);
        $service->linkKnowledgeItem($this->tenant, $uuid, $this->linkItemUuid, auth()->user());
        $this->linkItemUuid = '';
        session()->flash('status', 'Linked to knowledge item.');
    }

    public function addAlias(string $uuid, string $question, UnansweredQuestionReviewService $service): void
    {
        $this->authorize('manageKnowledgeAliases', $this->tenant);
        $service->addAliasFromQuestion($this->tenant, $uuid, [
            'alias' => $this->aliasText !== '' ? $this->aliasText : $question,
            'canonical_label' => mb_substr($question, 0, 120),
            'status' => 'active',
        ], auth()->user());
        $this->aliasText = '';
        session()->flash('status', 'Alias created.');
    }

    public function with(): array
    {
        return [
            'rows' => app(KnowledgeDiagnosticsService::class)->unansweredQuestions($this->tenant, [
                'tenant_site_id' => $this->siteId !== '' ? (int) $this->siteId : null,
                'review_status' => $this->reviewStatus,
                'per_page' => 15,
            ]),
            'sites' => $this->tenant->sites()->orderBy('name')->get(['id', 'name']),
            'canViewLeads' => auth()->user()?->can('manageTenantLeads', $this->tenant) ?? false,
        ];
    }
}; ?>

<x-slot:heading>Unanswered questions — {{ $tenant->name }}</x-slot:heading>

<div class="space-y-4">
    @if (session('status'))
        <div class="rounded-md border border-emerald-800 bg-emerald-950/40 px-3 py-2 text-sm text-emerald-200">{{ session('status') }}</div>
    @endif

    <p class="text-sm text-zinc-400">Visitor name, full mobile and email are hidden by default. Draft FAQs are never auto-published.</p>

    <div class="flex flex-wrap gap-3">
        <div>
            <label for="siteId" class="mb-1 block text-xs text-zinc-400">Site</label>
            <select id="siteId" wire:model.live="siteId" class="rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">All</option>
                @foreach ($sites as $site)
                    <option value="{{ $site->id }}">{{ $site->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="reviewStatus" class="mb-1 block text-xs text-zinc-400">Review status</label>
            <select id="reviewStatus" wire:model.live="reviewStatus" class="rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">Any</option>
                <option value="pending">Pending</option>
                <option value="reviewed">Reviewed</option>
                <option value="not_knowledge">Not knowledge</option>
                <option value="dismissed">Dismissed</option>
                <option value="linked">Linked</option>
                <option value="draft_created">Draft created</option>
            </select>
        </div>
    </div>

    <div class="space-y-3">
        @forelse ($rows as $row)
            <article class="rounded-lg border border-zinc-800 bg-zinc-900/40 p-4 text-sm text-zinc-300">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs text-zinc-500">{{ $row['conversation_ref'] }} · {{ $row['answered_at'] }} · {{ $row['assistant_response_type'] }}</p>
                    <span class="rounded bg-zinc-800 px-2 py-0.5 text-xs">{{ $row['review_status'] }}</span>
                </div>
                <p class="mt-2 break-words text-white">{{ $row['original_question'] }}</p>
                <p class="mt-1 text-xs text-zinc-500">Normalised: {{ $row['normalised_question'] }}</p>
                <p class="mt-1 text-xs text-zinc-500">
                    Intents: {{ is_array($row['detected_intents']) ? implode(', ', $row['detected_intents']) : '—' }}
                    · Entity: {{ $row['resolved_entity'] ?: '—' }}
                    · Location: {{ $row['resolved_location'] ?: '—' }}
                    · Similar: {{ $row['similar_question_count'] }}
                </p>
                @if (($row['possible_knowledge_matches'] ?? []) !== [])
                    <p class="mt-1 text-xs text-amber-200">Possible matches:
                        @foreach ($row['possible_knowledge_matches'] as $match)
                            {{ $match['title'] }} ({{ $match['score'] }})@if (! $loop->last), @endif
                        @endforeach
                    </p>
                @endif

                @can('reviewUnansweredQuestions', $tenant)
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button type="button" wire:click="markReviewed('{{ $row['assistant_message_uuid'] }}')" class="rounded border border-zinc-700 px-2 py-1 text-xs hover:bg-zinc-800">Mark reviewed</button>
                        <button type="button" wire:click="markNotKnowledge('{{ $row['assistant_message_uuid'] }}')" class="rounded border border-zinc-700 px-2 py-1 text-xs hover:bg-zinc-800">Not a knowledge issue</button>
                        <button type="button" wire:click="dismiss('{{ $row['assistant_message_uuid'] }}')" class="rounded border border-zinc-700 px-2 py-1 text-xs hover:bg-zinc-800">Dismiss duplicate</button>
                        <button type="button" wire:click="reopen('{{ $row['assistant_message_uuid'] }}')" class="rounded border border-zinc-700 px-2 py-1 text-xs hover:bg-zinc-800">Reopen</button>
                    </div>
                    <div class="mt-3 grid gap-2 md:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs text-zinc-400">Human answer for draft FAQ</label>
                            <textarea wire:model="draftAnswer" rows="2" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-2 py-1 text-xs text-white" placeholder="Required before publish; draft may start with placeholder."></textarea>
                            <button type="button" wire:click="createDraft('{{ $row['assistant_message_uuid'] }}', @js($row['original_question']))" class="mt-1 rounded bg-sky-800 px-2 py-1 text-xs text-white">Create draft FAQ</button>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs text-zinc-400">Link knowledge item UUID</label>
                            <input wire:model="linkItemUuid" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-2 py-1 text-xs text-white" />
                            <button type="button" wire:click="linkItem('{{ $row['assistant_message_uuid'] }}')" class="mt-1 rounded border border-zinc-700 px-2 py-1 text-xs">Link item</button>
                            <label class="mb-1 mt-2 block text-xs text-zinc-400">Add alias text</label>
                            <input wire:model="aliasText" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-2 py-1 text-xs text-white" />
                            <button type="button" wire:click="addAlias('{{ $row['assistant_message_uuid'] }}', @js($row['original_question']))" class="mt-1 rounded border border-zinc-700 px-2 py-1 text-xs">Add alias</button>
                        </div>
                    </div>
                @endcan

                @if ($canViewLeads)
                    <p class="mt-2 text-xs"><a class="text-sky-400 hover:underline" href="{{ route('tenant.leads.index', $tenant) }}">Open leads (authorised)</a></p>
                @endif
            </article>
        @empty
            <p class="rounded-lg border border-zinc-800 px-4 py-8 text-center text-zinc-500">No unanswered / fallback questions for this filter.</p>
        @endforelse
    </div>

    <div>{{ $rows->links() }}</div>
</div>
