<?php

use App\Models\Tenant;
use App\Models\TenantSite;
use App\Models\WidgetKey;
use App\Services\Tenancy\TenantSiteDomainService;
use App\Services\Tenancy\TenantSiteService;
use App\Services\Tenancy\TenantSiteVerificationService;
use App\Services\Widget\WidgetKeyService;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-configuration')] class extends Component
{
    public Tenant $tenant;

    public TenantSite $site;

    public string $domain = '';

    public string $keyName = 'Site widget key';

    public function mount(Tenant $tenant, TenantSite $site): void
    {
        abort_unless($site->tenant_id === $tenant->id, 404);
        $this->authorize('view', $site);
        $this->tenant = $tenant;
        $this->site = $site->load(['domains', 'widgetKeys']);
    }

    public function with(): array
    {
        return [
            'keys' => $this->site->widgetKeys()->latest()->get(),
            'embedBase' => url('/build'),
            'gatewayBase' => url('/widget/v1'),
        ];
    }

    public function addDomain(TenantSiteDomainService $service): void
    {
        $this->authorize('update', $this->site);

        $validated = $this->validate([
            'domain' => ['required', 'string', 'max:255'],
        ]);

        $service->add($this->site, $validated['domain'], auth()->user());
        $this->reset('domain');
        $this->site->refresh()->load('domains');
    }

    public function createKey(WidgetKeyService $service): void
    {
        $this->authorize('create', [WidgetKey::class, $this->tenant]);

        $validated = $this->validate([
            'keyName' => ['required', 'string', 'max:120'],
        ]);

        $service->create($this->tenant, $validated['keyName'], auth()->user(), $this->site->id);
        $this->reset('keyName');
        $this->site->refresh()->load('widgetKeys');
    }

    public function regenerateToken(TenantSiteVerificationService $verification): void
    {
        $this->authorize('update', $this->site);
        $this->site = $verification->regenerateToken($this->site, auth()->user());
    }
}; ?>

<x-slot:heading>{{ $site->name }} — Site settings</x-slot:heading>

<div class="grid gap-8 lg:grid-cols-2">
    <section class="space-y-4">
        <flux:heading size="sm">Site details</flux:heading>
        <dl class="grid gap-2 text-sm text-zinc-300">
            <div><dt class="text-zinc-500">Type</dt><dd>{{ $site->type->label() }}</dd></div>
            <div><dt class="text-zinc-500">Status</dt><dd>{{ $site->status->label() }}</dd></div>
            <div><dt class="text-zinc-500">Verification</dt><dd>{{ $site->verification_status->label() }}</dd></div>
            @if ($site->verification_token)
                <div><dt class="text-zinc-500">Verification token</dt><dd class="break-all font-mono text-xs">{{ $site->verification_token }}</dd></div>
            @endif
        </dl>
        @can('update', $site)
            <flux:button wire:click="regenerateToken" size="sm" variant="ghost">Regenerate verification token</flux:button>
        @endcan
    </section>

    <section class="space-y-4">
        <flux:heading size="sm">Domains</flux:heading>
        <ul class="space-y-2 text-sm">
            @foreach ($site->domains as $record)
                <li class="flex items-center justify-between rounded border border-zinc-800 px-3 py-2">
                    <span>{{ $record->domain }}</span>
                    <span class="text-zinc-500">{{ $record->verification_status->label() }}</span>
                </li>
            @endforeach
        </ul>
        @can('update', $site)
            <form wire:submit="addDomain" class="flex gap-2">
                <flux:input wire:model="domain" placeholder="Add domain" class="flex-1" />
                <flux:button type="submit" size="sm">Add</flux:button>
            </form>
        @endcan
    </section>

    <section class="space-y-4 lg:col-span-2">
        <flux:heading size="sm">Widget keys for this site</flux:heading>
        @can('create', [App\Models\WidgetKey::class, $tenant])
            <form wire:submit="createKey" class="flex gap-2">
                <flux:input wire:model="keyName" class="max-w-xs" />
                <flux:button type="submit" size="sm">Create key</flux:button>
            </form>
        @endcan
        @foreach ($keys as $key)
            <div class="rounded border border-zinc-800 p-4 text-sm" wire:key="key-{{ $key->uuid }}">
                <p class="font-medium text-white">{{ $key->name }}</p>
                <p class="mt-1 font-mono text-xs text-zinc-400">{{ $key->public_key }}</p>
                @if ($key->isActive())
                    <pre class="mt-3 overflow-x-auto rounded bg-zinc-950 p-3 text-xs text-zinc-300">&lt;script src="{{ $embedBase }}/widget.js" data-widget-key="{{ $key->public_key }}" data-gateway="{{ $gatewayBase }}" defer&gt;&lt;/script&gt;</pre>
                @endif
            </div>
        @endforeach
    </section>
</div>
