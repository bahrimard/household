<x-layouts.app :title="'Jual / lepas: '.$asset->name" :wide="true">
    @include('assets::partials.nav')

    @if (! $asset->isActive())
        <x-ui.alert type="warning">Aset ini sudah dilepas atau dijual dan tidak dapat dilepas lagi.</x-ui.alert>
    @else
        <x-ui.card title="Data pelepasan" subtitle="Isi lalu klik Pratinjau untuk melihat jurnal sebelum diposting.">
            <form method="GET" action="{{ route('assets.dispose.create', $asset->id) }}" class="grid gap-3 sm:grid-cols-3">
                <x-ui.input name="disposed_on" type="date" label="Tanggal pelepasan" :value="$input['disposed_on'] ?? ($householdToday ?? now()->format('Y-m-d'))" required />
                <div class="space-y-1"><label for="disposal_type" class="block text-sm font-medium text-slate-700">Jenis</label>
                    <select id="disposal_type" name="disposal_type" class="block w-full rounded-lg border-slate-300 text-sm">@foreach (['sold' => 'Dijual', 'disposed' => 'Dilepas (tanpa hasil)', 'written_off' => 'Dihapuskan'] as $v => $l)<option value="{{ $v }}" @selected(($input['disposal_type'] ?? 'sold') === $v)>{{ $l }}</option>@endforeach</select></div>
                <x-ui.input name="counterparty" label="Pembeli" :value="$input['counterparty'] ?? null" maxlength="150" />
                <x-ui.input name="proceeds" label="Harga jual" :value="$input['proceeds'] ?? null" inputmode="decimal" />
                <x-ui.input name="selling_costs" label="Biaya penjualan" :value="$input['selling_costs'] ?? null" inputmode="decimal" />
                <div class="space-y-1"><label for="proceeds_account_id" class="block text-sm font-medium text-slate-700">Diterima di akun</label>
                    <select id="proceeds_account_id" name="proceeds_account_id" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">Pilih akun</option>@foreach ($accounts as $a)<option value="{{ $a->id }}" @selected(($input['proceeds_account_id'] ?? '') === $a->id)>{{ $a->code }} {{ $a->name }}</option>@endforeach</select></div>
                <div class="sm:col-span-3"><x-ui.textarea name="notes" label="Catatan" :value="$input['notes'] ?? null" :rows="2" /></div>
                <div class="sm:col-span-3"><x-ui.button variant="secondary">Pratinjau jurnal</x-ui.button></div>
            </form>
        </x-ui.card>

        @if ($previewError)<x-ui.alert type="error">{{ $previewError }}</x-ui.alert>@endif

        @if ($preview)
            <x-ui.card title="Pratinjau" subtitle="Penyusutan jatuh tempo sampai tanggal pelepasan akan diposting lebih dulu ({{ $preview['pending_periods'] }} periode).">
                <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                    <div><dt class="text-slate-500">Biaya perolehan</dt><dd><x-ui.money :amount="$asset->acquisition_cost" :currency="$currency" /></dd></div>
                    <div><dt class="text-slate-500">Akumulasi penyusutan</dt><dd><x-ui.money :amount="$preview['accumulated']" :currency="$currency" /></dd></div>
                    <div><dt class="text-slate-500">Nilai buku</dt><dd><x-ui.money :amount="$preview['book_value']" :currency="$currency" /></dd></div>
                    <div><dt class="text-slate-500">Laba / rugi</dt><dd class="font-semibold"><x-ui.money :amount="$preview['gain_loss']" :currency="$currency" :signed="true" /></dd></div>
                </dl>
                <table class="mt-4 w-full text-sm">
                    <thead><tr class="text-left text-slate-500"><th class="py-2">Akun</th><th class="text-right">Debit</th><th class="text-right">Kredit</th></tr></thead>
                    <tbody>@foreach ($preview['journal'] as $l)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $l['code'] }} {{ $l['account'] }}</td><td class="text-right">@if (bccomp($l['debit'], '0', 4) > 0)<x-ui.money :amount="$l['debit']" :currency="$currency" />@endif</td><td class="text-right">@if (bccomp($l['credit'], '0', 4) > 0)<x-ui.money :amount="$l['credit']" :currency="$currency" />@endif</td></tr>@endforeach</tbody>
                </table>
                <form method="POST" action="{{ route('assets.dispose.store', $asset->id) }}" class="mt-4" onsubmit="return confirm('Posting jurnal pelepasan? Jurnal yang sudah diposting tidak dapat diubah.')">
                    @csrf
                    @foreach (['disposed_on', 'disposal_type', 'counterparty', 'proceeds', 'selling_costs', 'proceeds_account_id', 'notes'] as $f)
                        @if (($input[$f] ?? null) !== null)<input type="hidden" name="{{ $f }}" value="{{ $input[$f] }}">@endif
                    @endforeach
                    <x-ui.button variant="danger">Posting pelepasan</x-ui.button>
                </form>
            </x-ui.card>
        @endif
    @endif
</x-layouts.app>
