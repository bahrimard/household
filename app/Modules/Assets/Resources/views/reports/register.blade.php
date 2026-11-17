<x-layouts.app title="Register aset" :wide="true">
    @include('assets::partials.nav')
    <x-ui.card :subtitle="'Per '.\App\Shared\Support\Format::date($asOf)">
        <x-slot:actions>
            @foreach (['xlsx' => 'XLSX', 'csv' => 'CSV', 'pdf' => 'PDF'] as $f => $l)
                <a class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50" href="{{ route('assets.reports.register', $filters + ['as_of' => $asOf, 'format' => $f]) }}">Ekspor {{ $l }}</a>
            @endforeach
        </x-slot:actions>
        <form method="GET" class="mb-4 flex flex-wrap items-end gap-2 text-sm">
            <div><label for="as_of" class="block text-xs text-slate-500">Per tanggal</label><input id="as_of" type="date" name="as_of" value="{{ $asOf }}" class="rounded-lg border-slate-300 text-sm"></div>
            <div><label for="status" class="block text-xs text-slate-500">Status</label><select id="status" name="status" class="rounded-lg border-slate-300 text-sm"><option value="">Semua</option>@foreach (['active' => 'Aktif', 'sold' => 'Terjual', 'disposed' => 'Dilepas', 'written_off' => 'Dihapuskan'] as $v => $l)<option value="{{ $v }}" @selected(($filters['status'] ?? '') === $v)>{{ $l }}</option>@endforeach</select></div>
            <x-ui.button variant="secondary">Terapkan</x-ui.button>
        </form>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th class="py-2">Aset</th><th>Kategori</th><th>Diperoleh</th><th class="text-right">Biaya</th><th class="text-right">Akumulasi</th><th class="text-right">Nilai buku</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($rows as $r)
                        <tr class="border-t border-slate-100"><td class="py-1.5"><a class="text-brand-700 hover:underline" href="{{ route('assets.show', $r['id']) }}">{{ $r['name'] }}</a></td><td>{{ $r['category'] }}</td><td>{{ \App\Shared\Support\Format::date($r['acquisition_date']) }}</td><td class="text-right"><x-ui.money :amount="$r['acquisition_cost']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$r['accumulated']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$r['book_value']" :currency="$currency" /></td><td>{{ $r['status'] }}</td></tr>
                    @empty
                        <tr><td colspan="7" class="py-6 text-center text-slate-500">Tidak ada aset.</td></tr>
                    @endforelse
                    <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5" colspan="3">Total aset aktif ({{ $summary['count'] }})</td><td class="text-right"><x-ui.money :amount="$summary['total_cost']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$summary['total_accumulated']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$summary['total_book_value']" :currency="$currency" /></td><td></td></tr>
                </tbody>
            </table>
        </div>
    </x-ui.card>
</x-layouts.app>
