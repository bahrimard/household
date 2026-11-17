<x-layouts.app title="Aset" :wide="true">
    @include('assets::partials.nav')

    <div class="grid gap-3 sm:grid-cols-4">
        <x-ui.card><p class="text-xs text-slate-500">Aset aktif</p><p class="text-xl font-semibold">{{ $summary['count'] }}</p></x-ui.card>
        <x-ui.card><p class="text-xs text-slate-500">Total biaya perolehan</p><p class="text-xl font-semibold"><x-ui.money :amount="$summary['total_cost']" :currency="$currency" /></p></x-ui.card>
        <x-ui.card><p class="text-xs text-slate-500">Akumulasi penyusutan</p><p class="text-xl font-semibold"><x-ui.money :amount="$summary['total_accumulated']" :currency="$currency" /></p></x-ui.card>
        <x-ui.card><p class="text-xs text-slate-500">Total nilai buku</p><p class="text-xl font-semibold"><x-ui.money :amount="$summary['total_book_value']" :currency="$currency" /></p></x-ui.card>
    </div>

    <x-ui.card>
        <x-slot:actions>
            @if ($canManage)
                <a href="{{ route('assets.create') }}" class="rounded-lg bg-brand-600 px-3 py-1.5 text-sm text-white hover:bg-brand-700">Tambah aset</a>
                <form method="POST" action="{{ route('assets.depreciation.run') }}">@csrf<x-ui.button variant="secondary">Posting penyusutan jatuh tempo</x-ui.button></form>
            @endif
            <a href="{{ route('assets.reports.register', ['format' => 'xlsx']) }}" class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Ekspor XLSX</a>
        </x-slot:actions>

        <form method="GET" class="mb-4 grid gap-2 text-sm sm:grid-cols-4">
            <div><label for="q" class="block text-xs text-slate-500">Cari</label><input id="q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Nama / no. seri / lokasi" class="block w-full rounded-lg border-slate-300 text-sm"></div>
            <div><label for="category_id" class="block text-xs text-slate-500">Kategori</label>
                <select id="category_id" name="category_id" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua</option>@foreach ($categories as $c)<option value="{{ $c->id }}" @selected(($filters['category_id'] ?? '') === $c->id)>{{ $c->name }}</option>@endforeach</select></div>
            <div><label for="status" class="block text-xs text-slate-500">Status</label>
                <select id="status" name="status" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua</option>@foreach (['active' => 'Aktif', 'sold' => 'Terjual', 'disposed' => 'Dilepas', 'written_off' => 'Dihapuskan'] as $v => $l)<option value="{{ $v }}" @selected(($filters['status'] ?? '') === $v)>{{ $l }}</option>@endforeach</select></div>
            <div class="flex items-end gap-2"><x-ui.button>Terapkan filter</x-ui.button><a href="{{ route('assets.index') }}" class="rounded-lg px-3 py-2 text-sm text-slate-600 hover:bg-slate-100">Reset</a></div>
        </form>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th class="py-2">Aset</th><th>Kategori</th><th>Diperoleh</th><th class="text-right">Biaya</th><th class="text-right">Nilai buku</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($rows as $r)
                        <tr class="border-t border-slate-100 align-top">
                            <td class="py-2"><a class="font-medium text-brand-700 hover:underline" href="{{ route('assets.show', $r['id']) }}">{{ $r['name'] }}</a>@if ($r['serial_number'])<div class="text-xs text-slate-500">No. seri: {{ $r['serial_number'] }}</div>@endif</td>
                            <td>{{ $r['category'] }}</td>
                            <td class="whitespace-nowrap">{{ \App\Shared\Support\Format::date($r['acquisition_date']) }}</td>
                            <td class="text-right"><x-ui.money :amount="$r['acquisition_cost']" :currency="$currency" /></td>
                            <td class="text-right"><x-ui.money :amount="$r['book_value']" :currency="$currency" /></td>
                            <td><x-ui.badge :color="['active' => 'green', 'sold' => 'blue', 'disposed' => 'slate', 'written_off' => 'red'][$r['status']]">{{ ['active' => 'Aktif', 'sold' => 'Terjual', 'disposed' => 'Dilepas', 'written_off' => 'Dihapuskan'][$r['status']] }}</x-ui.badge></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-6 text-center text-slate-500">Belum ada aset yang cocok.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $assets->links() }}</div>
    </x-ui.card>
</x-layouts.app>
