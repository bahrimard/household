@php
    // Simpul tampil bila nama dirinya, pasangannya, atau keturunannya cocok dengan pencarian.
    $collect = function (array $n) use (&$collect): array {
        $names = [$n['name']];
        foreach ($n['spouses'] as $sp) { $names[] = $sp['name']; }
        foreach ($n['children'] as $c) { $names = array_merge($names, $collect($c)); }
        return $names;
    };
    $haystack = \Illuminate\Support\Str::lower(implode(' | ', $collect($node)));
@endphp
<li x-data="{ open: true }" x-show="!q || {{ json_encode($haystack) }}.includes(q.toLowerCase())" class="rounded-lg">
    <div class="flex flex-wrap items-center gap-2 rounded-lg px-2 py-1.5 hover:bg-slate-50">
        @if (count($node['children']))
            <button type="button" @click="open = !open" class="h-6 w-6 rounded text-slate-500 hover:bg-slate-200" :aria-expanded="open" aria-label="Buka/tutup cabang">
                <span x-text="open ? '▾' : '▸'"></span>
            </button>
        @else
            <span class="inline-block h-6 w-6"></span>
        @endif

        <a class="font-medium text-brand-700 hover:underline" href="{{ route('family.tree', $node['id']) }}">{{ $node['name'] }}</a>
        @if (! empty($node['relation']))<x-ui.badge color="blue">{{ $node['relation']['label'] }}</x-ui.badge>@endif
        @if ($node['is_deceased'])<x-ui.badge>almarhum</x-ui.badge>@endif
        @if ($node['birth_date'])<span class="text-xs text-slate-500">{{ \App\Shared\Support\Format::date($node['birth_date'], 'Y') }}@if ($node['death_date']) – {{ \App\Shared\Support\Format::date($node['death_date'], 'Y') }}@endif</span>@endif
        @foreach (($households[$node['id']] ?? []) as $h)<x-ui.badge color="green">{{ $h }}</x-ui.badge>@endforeach
        @if (! empty($node['relation']) && ! $node['detail'])<span class="text-xs text-slate-600">(detail dibatasi)</span>@endif
        @if (! empty($node['relation']) && $canEdit && ($node['relation']['verification'] ?? '') === 'unverified')
            <form method="POST" action="{{ route('family.relationships.confirm', $node['relation']['id']) }}" class="inline">@csrf
                <button class="text-xs text-emerald-700 hover:underline">konfirmasi</button></form>
        @endif
    </div>

    @foreach ($node['spouses'] as $s)
        <div class="ml-9 flex flex-wrap items-center gap-2 py-0.5 text-sm">
            <span class="text-slate-600">⚭</span>
            <a class="text-brand-700 hover:underline" href="{{ route('family.tree', $s['id']) }}">{{ $s['name'] }}</a>
            <x-ui.badge>{{ $s['relation']['label'] }}</x-ui.badge>
            @if ($s['relation']['status'] === 'ended')<x-ui.badge color="amber">berakhir {{ \App\Shared\Support\Format::date($s['relation']['end_date']) }}</x-ui.badge>@endif
            @if ($s['relation']['start_date'])<span class="text-xs text-slate-500">sejak {{ \App\Shared\Support\Format::date($s['relation']['start_date'], 'Y') }}</span>@endif
            @if ($canEdit && $s['relation']['status'] === 'active')
                <form method="POST" action="{{ route('family.relationships.end', $s['relation']['id']) }}" class="inline-flex items-center gap-1">@csrf
                    <input type="date" name="end_date" required class="rounded border-slate-300 py-0.5 text-xs" aria-label="Tanggal berakhir">
                    <button class="text-xs text-slate-500 hover:underline">akhiri</button>
                </form>
            @endif
        </div>
    @endforeach
    @foreach ($node['others'] as $o)
        <div class="ml-9 flex flex-wrap items-center gap-2 py-0.5 text-sm">
            <span class="text-slate-600">↔</span>
            <a class="text-brand-700 hover:underline" href="{{ route('family.tree', $o['id']) }}">{{ $o['name'] }}</a>
            <x-ui.badge>{{ $o['relation']['label'] }}</x-ui.badge>
        </div>
    @endforeach

    @if (count($node['children']))
        <ul x-show="open" class="ml-6 space-y-1 border-l border-slate-200 pl-3">
            @foreach ($node['children'] as $child)
                @include('family::tree.node', ['node' => $child, 'households' => $households, 'canEdit' => $canEdit, 'root' => false])
            @endforeach
        </ul>
    @endif
</li>
