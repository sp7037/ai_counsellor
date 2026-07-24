@php
    $tenant = $tenant ?? request()->route('tenant');
    $items = [
        ['label' => 'Overview', 'route' => 'tenant.knowledge.index', 'pattern' => 'tenant.knowledge.index'],
        ['label' => 'Inventory', 'route' => 'tenant.knowledge.inventory', 'pattern' => 'tenant.knowledge.inventory'],
        ['label' => 'Knowledge items', 'route' => 'tenant.knowledge.items', 'pattern' => 'tenant.knowledge.items'],
        ['label' => 'Aliases', 'route' => 'tenant.knowledge.aliases', 'pattern' => 'tenant.knowledge.aliases'],
        ['label' => 'Health', 'route' => 'tenant.knowledge.health', 'pattern' => 'tenant.knowledge.health'],
        ['label' => 'Unanswered', 'route' => 'tenant.knowledge.unanswered', 'pattern' => 'tenant.knowledge.unanswered'],
        ['label' => 'Search debugger', 'route' => 'tenant.knowledge.search-debugger', 'pattern' => 'tenant.knowledge.search-debugger'],
        ['label' => 'AI settings', 'route' => 'tenant.knowledge.counsellor-settings', 'pattern' => 'tenant.knowledge.counsellor-settings'],
        ['label' => 'Export', 'route' => 'tenant.knowledge.export', 'pattern' => 'tenant.knowledge.export'],
        ['label' => 'Fees', 'route' => 'tenant.knowledge.fees', 'pattern' => 'tenant.knowledge.fees'],
        ['label' => 'Eligibility', 'route' => 'tenant.knowledge.eligibility', 'pattern' => 'tenant.knowledge.eligibility'],
        ['label' => 'Documents', 'route' => 'tenant.knowledge.documents', 'pattern' => 'tenant.knowledge.documents'],
        ['label' => 'Course availability', 'route' => 'tenant.knowledge.course-institutions', 'pattern' => 'tenant.knowledge.course-institutions'],
        ['label' => 'Import', 'route' => 'tenant.knowledge.import', 'pattern' => 'tenant.knowledge.import'],
    ];
@endphp
<nav
    class="tenant-knowledge-nav sticky top-0 z-10 -mx-4 border-b border-zinc-800 bg-neutral-950 px-4 pb-3 pt-1 backdrop-blur-sm lg:-mx-6 lg:px-6"
    aria-label="Knowledge base sections"
>
    <p class="mb-2 text-xs font-medium uppercase tracking-wide text-zinc-500">Knowledge base</p>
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
