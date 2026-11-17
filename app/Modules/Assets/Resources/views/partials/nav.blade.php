@php
    $links = [
        ['assets.index', 'Daftar aset', 'assets.index'],
        ['assets.create', 'Tambah aset', 'assets.create'],
        ['assets.categories.index', 'Kategori', 'assets.categories.*'],
        ['assets.reports.register', 'Register', 'assets.reports.register'],
        ['assets.reports.schedule', 'Jadwal penyusutan', 'assets.reports.schedule'],
        ['assets.reports.by-category', 'Per kategori', 'assets.reports.by-category'],
    ];
@endphp
<nav class="flex flex-wrap gap-2" aria-label="Menu aset">
    @foreach ($links as [$route, $label, $match])
        <a href="{{ route($route) }}" class="tab" @if (request()->routeIs($match)) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
