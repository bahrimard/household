@php
    $tabs = [
        ['documents.*', 'documents.index', 'Dokumen'],
        ['will.*', 'will.index', 'Wasiat'],
        ['legacy.index', 'legacy.index', 'Akses darurat'],
        ['legacy.archive', 'legacy.archive', 'Arsip warisan'],
        ['legacy.trail', 'legacy.trail', 'Jejak'],
    ];
@endphp
<nav class="flex flex-wrap gap-2 text-sm" aria-label="Bagian dokumen dan warisan">
    @foreach ($tabs as [$match, $route, $label])
        <a href="{{ route($route) }}" @class(['rounded-lg px-3 py-1.5 ring-1', 'bg-brand-600 text-white ring-brand-600' => request()->routeIs($match), 'bg-white ring-slate-300 hover:bg-slate-50' => ! request()->routeIs($match)])>{{ $label }}</a>
    @endforeach
</nav>
