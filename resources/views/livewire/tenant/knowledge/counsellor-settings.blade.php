<?php

use App\Models\Tenant;
use App\Models\TenantSite;
use App\Services\Knowledge\CounsellorSettingsService;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-knowledge')] class extends Component {
    public Tenant $tenant;

    public string $scopeSiteId = '';

    public string $supportEmail = '';

    public string $whatsapp = '';

    public string $enquiryUrl = '';

    public string $responseTime = '';

    public string $humanHelpWording = '';

    public int $contactAfterFailures = 2;

    public bool $channelEmail = true;

    public bool $channelWhatsapp = true;

    public bool $channelEnquiry = true;

    public bool $progressiveEnabled = true;

    public string $fieldOrder = 'full_name,mobile,location,interested_entity,preferred_contact_time,email,start_timeline';

    public string $requiredFields = 'full_name,mobile';

    public string $optionalFields = 'location,interested_entity,preferred_contact_time,email,start_timeline';

    public string $disabledFields = '';

    public string $contactReadyFields = 'full_name,mobile';

    public int $reaskInterval = 2;

    public bool $emailRequired = false;

    public bool $preferredContactTimeRequired = false;

    /** @var array<string, string> */
    public array $sources = [];

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewKnowledgeDiagnostics', $tenant);
        $this->tenant = $tenant;
        $this->loadFromEffective();
    }

    public function updatedScopeSiteId(): void
    {
        $this->loadFromEffective();
    }

    public function save(CounsellorSettingsService $service): void
    {
        $this->authorize('manageCounsellorSettings', $this->tenant);

        $payload = [
            CounsellorSettingsService::META_CONTACT => [
                'support_email' => $this->supportEmail,
                'whatsapp' => $this->whatsapp,
                'enquiry_url' => $this->enquiryUrl,
                'response_time' => $this->responseTime,
                'human_help_wording' => $this->humanHelpWording,
                'contact_after_failures' => $this->contactAfterFailures,
                'channels' => [
                    'email' => $this->channelEmail,
                    'whatsapp' => $this->channelWhatsapp,
                    'enquiry_url' => $this->channelEnquiry,
                ],
            ],
            CounsellorSettingsService::META_PROGRESSIVE => [
                'enabled' => $this->progressiveEnabled,
                'field_order' => $this->csvList($this->fieldOrder),
                'required_fields' => $this->csvList($this->requiredFields),
                'optional_fields' => $this->csvList($this->optionalFields),
                'disabled_fields' => $this->csvList($this->disabledFields),
                'contact_ready_fields' => $this->csvList($this->contactReadyFields),
                'reask_after_visitor_turns' => $this->reaskInterval,
                'email_required' => $this->emailRequired,
                'preferred_contact_time_required' => $this->preferredContactTimeRequired,
            ],
        ];

        if ($this->scopeSiteId !== '') {
            $site = TenantSite::query()
                ->where('tenant_id', $this->tenant->id)
                ->where('id', (int) $this->scopeSiteId)
                ->firstOrFail();
            $effective = $service->updateSite($this->tenant, $site, $payload, auth()->user());
        } else {
            $effective = $service->updateTenant($this->tenant, $payload, auth()->user());
        }

        $this->applyEffective($effective);
        session()->flash('status', 'Counsellor settings saved.');
    }

    public function with(): array
    {
        return [
            'sites' => $this->tenant->sites()->orderBy('name')->get(['id', 'name']),
        ];
    }

    private function loadFromEffective(): void
    {
        $site = null;
        if ($this->scopeSiteId !== '') {
            $site = TenantSite::query()
                ->where('tenant_id', $this->tenant->id)
                ->where('id', (int) $this->scopeSiteId)
                ->first();
        }
        $effective = app(CounsellorSettingsService::class)->effective($this->tenant->fresh(['settings']), $site);
        $this->applyEffective($effective);
    }

    /**
     * @param  array{knowledge_contact: array<string, mixed>, progressive_qualification: array<string, mixed>, sources: array<string, string>}  $effective
     */
    private function applyEffective(array $effective): void
    {
        $c = $effective['knowledge_contact'];
        $p = $effective['progressive_qualification'];
        $this->sources = $effective['sources'];
        $this->supportEmail = (string) ($c['support_email'] ?? '');
        $this->whatsapp = (string) ($c['whatsapp'] ?? '');
        $this->enquiryUrl = (string) ($c['enquiry_url'] ?? '');
        $this->responseTime = (string) ($c['response_time'] ?? '');
        $this->humanHelpWording = (string) ($c['human_help_wording'] ?? '');
        $this->contactAfterFailures = (int) ($c['contact_after_failures'] ?? 2);
        $channels = is_array($c['channels'] ?? null) ? $c['channels'] : [];
        $this->channelEmail = (bool) ($channels['email'] ?? true);
        $this->channelWhatsapp = (bool) ($channels['whatsapp'] ?? true);
        $this->channelEnquiry = (bool) ($channels['enquiry_url'] ?? true);
        $this->progressiveEnabled = (bool) ($p['enabled'] ?? true);
        $this->fieldOrder = implode(',', (array) ($p['field_order'] ?? []));
        $this->requiredFields = implode(',', (array) ($p['required_fields'] ?? []));
        $this->optionalFields = implode(',', (array) ($p['optional_fields'] ?? []));
        $this->disabledFields = implode(',', (array) ($p['disabled_fields'] ?? []));
        $this->contactReadyFields = implode(',', (array) ($p['contact_ready_fields'] ?? []));
        $this->reaskInterval = (int) ($p['reask_after_visitor_turns'] ?? 2);
        $this->emailRequired = (bool) ($p['email_required'] ?? false);
        $this->preferredContactTimeRequired = (bool) ($p['preferred_contact_time_required'] ?? false);
    }

    /**
     * @return list<string>
     */
    private function csvList(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }
}; ?>

<x-slot:heading>AI counsellor settings — {{ $tenant->name }}</x-slot:heading>

<div class="space-y-4">
    @if (session('status'))
        <div class="rounded-md border border-emerald-800 bg-emerald-950/40 px-3 py-2 text-sm text-emerald-200">{{ session('status') }}</div>
    @endif

    <p class="text-sm text-zinc-400">Provider secrets are not shown here. Site overrides apply only when a site is selected for editing.</p>

    <div>
        <label for="scopeSiteId" class="mb-1 block text-xs text-zinc-400">Edit scope</label>
        <select id="scopeSiteId" wire:model.live="scopeSiteId" class="rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white">
            <option value="">Tenant defaults</option>
            @foreach ($sites as $site)
                <option value="{{ $site->id }}">Site override: {{ $site->name }}</option>
            @endforeach
        </select>
    </div>

    <form wire:submit="save" class="space-y-6">
        <section class="rounded-lg border border-zinc-800 p-4">
            <h2 class="text-sm font-medium text-white">Knowledge fallback / contact</h2>
            <div class="mt-3 grid gap-3 md:grid-cols-2">
                <div>
                    <label for="supportEmail" class="mb-1 block text-xs text-zinc-400">Support email <span class="text-zinc-600">({{ $sources['support_email'] ?? 'platform default' }})</span></label>
                    <input id="supportEmail" type="email" wire:model="supportEmail" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                    @error('support_email') <p class="mt-1 text-xs text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="whatsapp" class="mb-1 block text-xs text-zinc-400">WhatsApp / contact number <span class="text-zinc-600">({{ $sources['whatsapp'] ?? 'platform default' }})</span></label>
                    <input id="whatsapp" wire:model="whatsapp" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div>
                    <label for="enquiryUrl" class="mb-1 block text-xs text-zinc-400">Enquiry URL <span class="text-zinc-600">({{ $sources['enquiry_url'] ?? 'platform default' }})</span></label>
                    <input id="enquiryUrl" type="url" wire:model="enquiryUrl" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" placeholder="https://" />
                    @error('enquiry_url') <p class="mt-1 text-xs text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="contactAfterFailures" class="mb-1 block text-xs text-zinc-400">Contact after failures <span class="text-zinc-600">({{ $sources['contact_after_failures'] ?? 'platform default' }})</span></label>
                    <input id="contactAfterFailures" type="number" min="1" max="10" wire:model="contactAfterFailures" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div class="md:col-span-2">
                    <label for="humanHelpWording" class="mb-1 block text-xs text-zinc-400">Human-help wording</label>
                    <input id="humanHelpWording" wire:model="humanHelpWording" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div class="md:col-span-2 flex flex-wrap gap-4 text-sm text-zinc-300">
                    <label class="inline-flex items-center gap-2"><input type="checkbox" wire:model="channelEmail" /> Email channel</label>
                    <label class="inline-flex items-center gap-2"><input type="checkbox" wire:model="channelWhatsapp" /> WhatsApp channel</label>
                    <label class="inline-flex items-center gap-2"><input type="checkbox" wire:model="channelEnquiry" /> Enquiry URL channel</label>
                </div>
            </div>
        </section>

        <section class="rounded-lg border border-zinc-800 p-4">
            <h2 class="text-sm font-medium text-white">Progressive qualification</h2>
            <div class="mt-3 grid gap-3 md:grid-cols-2">
                <label class="inline-flex items-center gap-2 text-sm text-zinc-300 md:col-span-2">
                    <input type="checkbox" wire:model="progressiveEnabled" /> Enabled
                    <span class="text-xs text-zinc-600">({{ $sources['progressive_enabled'] ?? 'platform default' }})</span>
                </label>
                <div class="md:col-span-2">
                    <label for="fieldOrder" class="mb-1 block text-xs text-zinc-400">Field order (comma-separated)</label>
                    <input id="fieldOrder" wire:model="fieldOrder" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                    @error('field_order') <p class="mt-1 text-xs text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="requiredFields" class="mb-1 block text-xs text-zinc-400">Required fields</label>
                    <input id="requiredFields" wire:model="requiredFields" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                    @error('required_fields') <p class="mt-1 text-xs text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="optionalFields" class="mb-1 block text-xs text-zinc-400">Optional fields</label>
                    <input id="optionalFields" wire:model="optionalFields" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div>
                    <label for="disabledFields" class="mb-1 block text-xs text-zinc-400">Disabled fields</label>
                    <input id="disabledFields" wire:model="disabledFields" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div>
                    <label for="contactReadyFields" class="mb-1 block text-xs text-zinc-400">Contact-ready fields</label>
                    <input id="contactReadyFields" wire:model="contactReadyFields" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div>
                    <label for="reaskInterval" class="mb-1 block text-xs text-zinc-400">Re-ask interval (visitor turns)</label>
                    <input id="reaskInterval" type="number" min="1" max="20" wire:model="reaskInterval" class="w-full rounded-md border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm text-white" />
                </div>
                <div class="flex flex-col gap-2 text-sm text-zinc-300">
                    <label class="inline-flex items-center gap-2"><input type="checkbox" wire:model="emailRequired" /> Email required</label>
                    <label class="inline-flex items-center gap-2"><input type="checkbox" wire:model="preferredContactTimeRequired" /> Preferred contact time required</label>
                </div>
            </div>
        </section>

        @can('manageCounsellorSettings', $tenant)
            <button type="submit" class="rounded-md bg-sky-700 px-4 py-2 text-sm text-white hover:bg-sky-600">Save settings</button>
        @endcan
    </form>
</div>
