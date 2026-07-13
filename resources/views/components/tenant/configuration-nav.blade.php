@php
    $tenant = $tenant ?? request()->route('tenant');
    $items = [
        ['label' => 'Overview', 'route' => 'tenant.configuration.index', 'pattern' => 'tenant.configuration.index'],
        ['label' => 'Branding', 'route' => 'tenant.configuration.branding', 'pattern' => 'tenant.configuration.branding'],
        ['label' => 'Launcher', 'route' => 'tenant.configuration.launcher', 'pattern' => 'tenant.configuration.launcher'],
        ['label' => 'Assistant', 'route' => 'tenant.configuration.assistant', 'pattern' => 'tenant.configuration.assistant'],
        ['label' => 'Office hours', 'route' => 'tenant.configuration.office-hours', 'pattern' => 'tenant.configuration.office-hours'],
        ['label' => 'Services', 'route' => 'tenant.configuration.services', 'pattern' => 'tenant.configuration.services'],
        ['label' => 'Courses', 'route' => 'tenant.configuration.courses', 'pattern' => 'tenant.configuration.courses'],
        ['label' => 'Institutions', 'route' => 'tenant.configuration.institutions', 'pattern' => 'tenant.configuration.institutions'],
        ['label' => 'Locations', 'route' => 'tenant.configuration.locations', 'pattern' => 'tenant.configuration.locations'],
        ['label' => 'Sites', 'route' => 'tenant.configuration.sites.index', 'pattern' => 'tenant.configuration.sites.*'],
        ['label' => 'Widget keys', 'route' => 'tenant.widget.index', 'pattern' => 'tenant.widget.index'],
    ];
@endphp
<nav
    class="tenant-config-nav sticky top-0 z-10 -mx-4 border-b border-zinc-800 bg-neutral-950 px-4 pb-3 pt-1 backdrop-blur-sm lg:-mx-6 lg:px-6"
    aria-label="Configuration sections"
>
    <p class="mb-2 text-xs font-medium uppercase tracking-wide text-zinc-500">Configuration</p>
    <div class="flex gap-2 overflow-x-auto pb-1 [scrollbar-width:thin]">
        @foreach ($items as $item)
            <a
                href="{{ route($item['route'], $tenant) }}"
                wire:navigate
                title="{{ $item['label'] }}"
                @class([
                    'shrink-0 whitespace-nowrap rounded-full border px-3 py-1.5 text-sm transition',
                    'border-zinc-600 bg-zinc-800 text-white' => request()->routeIs($item['pattern']),
                    'border-zinc-800 text-zinc-400 hover:border-zinc-700 hover:bg-zinc-900 hover:text-white' => ! request()->routeIs($item['pattern']),
                ])
            >{{ $item['label'] }}</a>
        @endforeach
    </div>
</nav>
