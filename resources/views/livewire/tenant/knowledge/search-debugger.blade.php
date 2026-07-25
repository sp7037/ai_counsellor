<?php

use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeSearchDryRunService;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-knowledge')] class extends Component {
    public Tenant $tenant;

    public string $question = '';

    public string $siteId = '';

    public string $previousEntity = '';

    public string $previousLocation = '';

    public string $languageStyle = '';

    /** @var array<string, mixed>|null */
    public ?array $result = null;

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewKnowledgeDiagnostics', $tenant);
        $this->tenant = $tenant;
    }

    public function run(KnowledgeSearchDryRunService $dryRun): void
    {
        $this->authorize('viewKnowledgeDiagnostics', $this->tenant);
        $this->validate(['question' => 'required|string|max:2000']);

        $this->result = $dryRun->dryRun($this->tenant, $this->question, [
            'tenant_site_id' => $this->siteId !== '' ? (int) $this->siteId : null,
            'previous_entity' => $this->previousEntity !== '' ? $this->previousEntity : null,
            'previous_location' => $this->previousLocation !== '' ? $this->previousLocation : null,
            'language_style' => $this->languageStyle !== '' ? $this->languageStyle : null,
        ]);
    }

    public function with(): array
    {
        return [
            'sites' => $this->tenant->sites()->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<x-slot:heading>Test knowledge search — {{ $tenant->name }}</x-slot:heading>

<div class="space-y-4">
    <p class="text-sm text-zinc-400">Deterministic dry-run. Does not create leads, conversations, messages, or consume AI usage. Provider-generated preview is not enabled.</p>

    <form wire:submit="run" class="grid gap-3 rounded-lg border border-zinc-800 bg-zinc-900/40 p-4 md:grid-cols-2">
        <div class="md:col-span-2">
            <label for="question" class="mb-1 block text-xs text-zinc-400">Visitor-style question</label>
            <textarea id="question" wire:model="question" rows="3" required class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white"></textarea>
        </div>
        <div>
            <label for="siteId" class="mb-1 block text-xs text-zinc-400">Tenant site</label>
            <select id="siteId" wire:model="siteId" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
                <option value="">Default / all</option>
                @foreach ($sites as $site)
                    <option value="{{ $site->id }}">{{ $site->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="languageStyle" class="mb-1 block text-xs text-zinc-400">Language style</label>
            <input id="languageStyle" wire:model="languageStyle" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" placeholder="en / roman_hindi" />
        </div>
        <div>
            <label for="previousEntity" class="mb-1 block text-xs text-zinc-400">Simulated previous course/entity</label>
            <input id="previousEntity" wire:model="previousEntity" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
        </div>
        <div>
            <label for="previousLocation" class="mb-1 block text-xs text-zinc-400">Simulated previous location</label>
            <input id="previousLocation" wire:model="previousLocation" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
        </div>
        <div class="md:col-span-2">
            <button type="submit" class="rounded-md bg-sky-700 px-4 py-2 text-sm text-white hover:bg-sky-600">Run dry-run</button>
        </div>
    </form>

    @if ($result)
        <div class="space-y-3 rounded-lg border border-zinc-800 p-4 text-sm text-zinc-300">
            <h2 class="text-base text-white">Diagnostics</h2>
            <dl class="grid gap-2 md:grid-cols-2">
                <div><dt class="text-xs text-zinc-500">Original</dt><dd class="break-words">{{ $result['original_query'] }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Normalised</dt><dd class="break-words">{{ $result['normalised_query'] }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Tokens</dt><dd>{{ implode(', ', $result['meaningful_tokens'] ?? []) }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Language</dt><dd>{{ $result['language_style'] }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Intents</dt><dd>{{ implode(', ', $result['detected_intents'] ?? []) }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Detected intent</dt><dd>{{ $result['detected_intent'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Alias status</dt><dd>{{ $result['alias_resolution']['status'] ?? '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Entity</dt><dd>{{ $result['resolved_entity'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Explicit course</dt><dd>{{ ! empty($result['explicit_course']) ? 'yes' : 'no' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Canonical course</dt><dd>{{ $result['canonical_course'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Structured resolver</dt><dd>{{ $result['structured_resolver_selected'] ?? '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Fee resolver skipped</dt><dd>{{ $result['structured_fee_resolver_skipped_reason'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Store link</dt><dd class="break-words">{{ $result['document_store_link_result']['url'] ?? '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Book knowledge hits</dt><dd>{{ count($result['book_knowledge_result'] ?? []) }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Ambiguity</dt><dd>{{ $result['ambiguity_state'] }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Location</dt><dd>{{ $result['resolved_location'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Response type</dt><dd class="text-white">{{ $result['proposed_response_type'] }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Fallback counter effect</dt><dd>{{ ! empty($result['fallback_counter_effect']) ? 'yes' : 'no' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Progressive lead would activate</dt><dd>{{ ! empty($result['progressive_lead_would_activate']) ? 'yes' : 'no' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Next lead field</dt><dd>{{ ($result['next_missing_lead_field'] ?? $result['next_lead_field'] ?? null) ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Location already present</dt><dd>{{ ! empty($result['location_already_present']) ? 'yes' : 'no' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Location source</dt><dd>{{ $result['location_source'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Lead complete</dt><dd>{{ ! empty($result['lead_complete']) ? 'yes' : 'no' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Resolved visitor name</dt><dd>{{ $result['resolved_visitor_name'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Name source</dt><dd>{{ $result['name_source'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Resolved mobile</dt><dd>{{ $result['resolved_mobile'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Mobile source</dt><dd>{{ $result['mobile_source'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Resolved city</dt><dd>{{ $result['resolved_city'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">City source</dt><dd>{{ $result['city_source'] ?: '—' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Handoff eligible</dt><dd>{{ ! empty($result['handoff_eligible']) ? 'yes' : 'no' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Handoff requested</dt><dd>{{ ! empty($result['handoff_requested']) ? 'yes' : 'no' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Restored session</dt><dd>{{ ! empty($result['restored_session']) ? 'yes' : 'no' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">Conversation restarted</dt><dd>{{ ! empty($result['conversation_restarted']) ? 'yes' : 'no' }}</dd></div>
                <div><dt class="text-xs text-zinc-500">DB writes detected</dt><dd>{{ empty($result['database_writes_detected']) ? 'none' : 'unexpected' }}</dd></div>
            </dl>

            <section>
                <h3 class="text-sm text-white">Intent subqueries</h3>
                <ul class="mt-1 list-disc pl-5">
                    @foreach ($result['intent_subqueries'] ?? [] as $sub)
                        <li>{{ $sub['intent'] }}: {{ $sub['subquery'] }}</li>
                    @endforeach
                </ul>
            </section>

            <section>
                <h3 class="text-sm text-white">Candidates</h3>
                <ul class="mt-1 space-y-2">
                    @forelse ($result['candidates'] ?? [] as $candidate)
                        <li class="rounded border border-zinc-800 p-2">
                            <p class="text-white">{{ $candidate['title'] }} <span class="text-zinc-500">({{ $candidate['score'] }})</span></p>
                            <p class="text-xs text-zinc-500 break-words">{{ implode(', ', $candidate['score_reasons'] ?? []) }}</p>
                        </li>
                    @empty
                        <li class="text-zinc-500">No candidates</li>
                    @endforelse
                </ul>
            </section>

            <section>
                <h3 class="text-sm text-white">Evidence by intent</h3>
                @foreach ($result['evidence_by_intent'] ?? [] as $intent => $hits)
                    <p class="mt-2 text-xs uppercase text-zinc-500">{{ $intent }}</p>
                    <ul class="list-disc pl-5">
                        @forelse ($hits as $hit)
                            <li>{{ $hit['title'] }} ({{ $hit['score'] }})</li>
                        @empty
                            <li class="text-zinc-500">Missing</li>
                        @endforelse
                    </ul>
                @endforeach
                @if (($result['missing_requested_intents'] ?? []) !== [])
                    <p class="mt-2 text-amber-200">Missing intents: {{ implode(', ', $result['missing_requested_intents']) }}</p>
                @endif
            </section>

            <section>
                <h3 class="text-sm text-white">Answer preview</h3>
                <p class="mt-1 whitespace-pre-wrap break-words text-zinc-200">{{ $result['answer_preview'] }}</p>
            </section>
        </div>
    @endif
</div>
