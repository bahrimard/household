{{-- Tautan ekspor. Variabel: $route (nama rute), $query (array), $formats (daftar format) --}}
<div class="flex flex-wrap gap-2 text-sm">
    @foreach ($formats as $f)
        <a class="btn btn-secondary" href="{{ route($route, ($params ?? []) + $query + ['format' => $f]) }}">Ekspor {{ strtoupper($f) }}</a>
    @endforeach
</div>
