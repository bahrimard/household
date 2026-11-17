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
<nav class="-mx-1 flex gap-1 overflow-x-auto pb-1 text-sm" aria-label="Menu aset">
    @foreach ($links as [$route, $label, $match])
        <a href="{{ route($route) }}" @class(['whitespace-nowrap rounded-lg px-3 py-1.5', 'bg-brand-600 text-white' => request()->routeIs($match), 'bg-white text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50' => ! request()->routeIs($match)])>{{ $label }}</a>
    @endforeach
</nav>
