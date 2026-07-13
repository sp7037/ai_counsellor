<?php

use App\Enums\Tenancy\TenantSiteType;
use App\Models\Tenant;
use App\Models\TenantSite;
use App\Services\Tenancy\EntitlementSiteResolver;
use App\Services\Tenancy\TenantSiteLimitService;
use App\Services\Tenancy\TenantSiteSchema;
use App\Services\Tenancy\TenantSiteService;
use App\Services\Tenancy\TenantSiteVerificationService;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layouts.tenant-configuration')] class extends Component
{
    public Tenant $tenant;

    public bool $showCreate = false;

    public string $name = '';

    public string $type = 'website';

    public string $primary_domain = '';

    public string $notes = '';

    public function mount(Tenant $tenant): void
    {
        $this->authorize('viewAny', [TenantSite::class, $tenant]);
        $this->tenant = $tenant;
    }

    public function with(TenantSiteLimitService $limits, EntitlementSiteResolver $entitlements, TenantSiteSchema $schema): array
    {
        if (! $schema->isMigrated()) {
            return [
                'sitesMigrated' => false,
                'sites' => collect(),
                'canCreate' => false,
                'upgradeMessage' => null,
                'allowedCount' => null,
                'activeCount' => 0,
                'multiSiteEnabled' => false,
                'types' => TenantSiteType::cases(),
            ];
        }

        $sites = $this->tenant->sites()
            ->withCount(['leads', 'conversations'])
            ->with(['domains'])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return [
            'sitesMigrated' => true,
            'sites' => $sites,
            'canCreate' => $limits->canCreateSite($this->tenant),
            'upgradeMessage' => $limits->upgradeMessage($this->tenant),
            'allowedCount' => $limits->allowedSiteCount($this->tenant),
            'activeCount' => $limits->activeSiteCount($this->tenant),
            'multiSiteEnabled' => $entitlements->multiSiteManagementEnabled($this->tenant),
            'types' => TenantSiteType::cases(),
        ];
    }

    public function createSite(TenantSiteService $service, TenantSiteSchema $schema): void
    {
        if (! $schema->isMigrated()) {
            return;
        }

        $this->authorize('create', [TenantSite::class, $this->tenant]);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'string'],
            'primary_domain' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $service->create($this->tenant, $validated, auth()->user());

        $this->reset('name', 'primary_domain', 'notes', 'showCreate');
        $this->type = TenantSiteType::Website->value;
    }
}; ?>

<x-slot:heading>Sites / Websites / Apps — {{ $tenant->name }}</x-slot:heading>

<div class="space-y-6">
    @if (! $sitesMigrated)
        <div class="rounded-lg border border-amber-500/40 bg-amber-500/10 p-4 text-sm text-amber-100">
            <p class="font-medium">Database update required</p>
            <p class="mt-1 text-amber-200/90">The sites feature needs a one-time database migration on the server. Ask your administrator to run <code class="rounded bg-black/30 px-1">php artisan migrate --force</code>, then reload this page.</p>
        </div>
    @else
    @if ($sites->count() <= 1 && ! $multiSiteEnabled)
        <p class="text-sm text-zinc-500">Your organisation currently uses one website. Add more sites when your plan allows multi-site management.</p>
    @endif
    <div class="rounded-lg border border-zinc-800 bg-zinc-900/50 p-4">
        <p class="text-sm text-zinc-400">
            Plan allows
            <span class="font-medium text-white">{{ $allowedCount === null ? 'unlimited' : $allowedCount }}</span>
            site(s). Active: {{ $activeCount }}.
        </p>
        @if (! $canCreate)
            <p class="mt-2 text-sm text-amber-400">{{ $upgradeMessage }}</p>
        @endif
    </div>

    @can('create', [App\Models\TenantSite::class, $tenant])
        @if ($canCreate)
            <flux:button wire:click="$set('showCreate', true)" size="sm">Add website / app</flux:button>
        @endif
    @endcan

    @if ($showCreate)
        <form wire:submit="createSite" class="grid gap-4 rounded-lg border border-zinc-800 p-4 md:grid-cols-2">
            <flux:input wire:model="name" label="Site / app name" required />
            <flux:select wire:model="type" label="Type">
                @foreach ($types as $siteType)
                    <option value="{{ $siteType->value }}">{{ $siteType->label() }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="primary_domain" label="Primary domain" placeholder="example.com" class="md:col-span-2" required />
            <flux:textarea wire:model="notes" label="Notes" class="md:col-span-2" />
            <div class="flex gap-2 md:col-span-2">
                <flux:button type="submit" size="sm">Create site</flux:button>
                <flux:button type="button" wire:click="$set('showCreate', false)" variant="ghost" size="sm">Cancel</flux:button>
            </div>
        </form>
    @endif

    <div class="overflow-x-auto rounded-lg border border-zinc-800">
        <table class="min-w-full text-sm">
            <thead class="border-b border-zinc-800 bg-zinc-900/80 text-left text-zinc-400">
                <tr>
                    <th class="px-4 py-3">Name</th>
                    <th class="px-4 py-3">Type</th>
                    <th class="px-4 py-3">Primary domain</th>
                    <th class="px-4 py-3">Verification</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Last seen</th>
                    <th class="px-4 py-3">Leads</th>
                    <th class="px-4 py-3">Conversations</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-800">
                @forelse ($sites as $site)
                    <tr wire:key="site-{{ $site->uuid }}">
                        <td class="px-4 py-3 text-white">
                            {{ $site->name }}
                            @if ($site->is_default)
                                <span class="ml-1 text-xs text-zinc-500">(default)</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">{{ $site->type->label() }}</td>
                        <td class="px-4 py-3">{{ $site->primary_domain ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $site->verification_status->label() }}</td>
                        <td class="px-4 py-3">{{ $site->status->label() }}</td>
                        <td class="px-4 py-3">{{ $site->last_seen_at?->diffForHumans() ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $site->leads_count }}</td>
                        <td class="px-4 py-3">{{ $site->conversations_count }}</td>
                        <td class="px-4 py-3">
                            <flux:button href="{{ route('tenant.configuration.sites.show', [$tenant, $site]) }}" wire:navigate size="xs" variant="ghost">Manage</flux:button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="px-4 py-6 text-center text-zinc-500">No sites configured yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @endif
</div>
