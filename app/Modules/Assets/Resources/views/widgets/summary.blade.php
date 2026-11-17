@php
    $max = '1';
    foreach ($trend as $p) {
        if (bccomp($p['book_value'], $max, 4) > 0) {
            $max = $p['book_value'];
        }
    }
@endphp
<x-ui.card title="Aset rumah tangga" subtitle="Nilai buku menurut jadwal penyusutan" class="lg:col-span-2">
    <x-slot:actions><a href="{{ route('assets.index') }}" class="text-sm text-brand-700 hover:underline">Buka aset</a></x-slot:actions>
    <dl class="grid grid-cols-3 gap-3 text-sm">
        <div><dt class="text-slate-500">Aset aktif</dt><dd class="font-semibold">{{ $summary['count'] }}</dd></div>
        <div><dt class="text-slate-500">Biaya perolehan</dt><dd class="font-semibold"><x-ui.money :amount="$summary['total_cost']" :currency="$currency" /></dd></div>
        <div><dt class="text-slate-500">Nilai buku</dt><dd class="font-semibold"><x-ui.money :amount="$summary['total_book_value']" :currency="$currency" /></dd></div>
    </dl>
    <div class="mt-3 flex h-12 items-end gap-1" role="img" aria-label="Tren nilai buku 6 bulan terakhir">
        @foreach ($trend as $p)
            <div class="flex-1 rounded-t bg-brand-500/70" style="height: {{ max(4, (int) bcdiv(bcmul($p['book_value'], '100', 4), $max, 0)) }}%" title="{{ \App\Shared\Support\Format::date($p['date'], 'M Y') }}: {{ \App\Shared\Support\Format::money($p['book_value'], $currency) }}"></div>
        @endforeach
    </div>
</x-ui.card>
