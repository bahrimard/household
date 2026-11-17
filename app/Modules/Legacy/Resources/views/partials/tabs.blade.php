@php
    $tabs = [
        ['documents.*', 'documents.index', 'Dokumen'],
        ['will.*', 'will.index', 'Wasiat'],
        ['legacy.index', 'legacy.index', 'Akses darurat'],
        ['legacy.archive', 'legacy.archive', 'Arsip warisan'],
        ['legacy.trail', 'legacy.trail', 'Jejak'],
    ];
@endphp
<nav class="flex flex-wrap gap-2" aria-label="Bagian dokumen dan warisan">
    @foreach ($tabs as [$match, $route, $label])
        <a href="{{ route($route) }}" class="tab" @if (request()->routeIs($match)) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
