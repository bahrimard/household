{{-- Tautan ekspor. Variabel: $route (nama rute), $query (array), $formats (daftar format) --}}
<div class="flex flex-wrap gap-2 text-sm">
    @foreach ($formats as $f)
        <a class="rounded-lg bg-white px-3 py-1.5 ring-1 ring-slate-300 hover:bg-slate-50" href="{{ route($route, ($params ?? []) + $query + ['format' => $f]) }}">Ekspor {{ strtoupper($f) }}</a>
    @endforeach
</div>
