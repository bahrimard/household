@php($advice = $result['advice'] ?? null)
<x-layouts.app :title="'Asisten harga jual: '.$asset->name" :wide="true">
    @include('assets::partials.nav')

    @if (! $asset->isActive())
        <x-ui.alert type="warning">Aset ini sudah dilepas; asisten harga hanya untuk aset aktif.</x-ui.alert>
    @else
        <x-ui.card title="Parameter" subtitle="Nilai buku, estimasi nilai pasar, dan harga minimum dihitung terpisah.">
            <form method="GET" action="{{ route('assets.advisor', $asset->id) }}" class="grid gap-3 sm:grid-cols-3">
                <div class="space-y-1"><label for="policy" class="block text-sm font-medium text-slate-700">Definisi "tidak rugi"</label>
                    <select id="policy" name="policy" class="block w-full rounded-lg border-slate-300 text-sm">@foreach ($policies as $v => $l)<option value="{{ $v }}" @selected(($params['policy'] ?? 'book_value') === $v)>{{ $l }}</option>@endforeach</select></div>
                <x-ui.input name="custom_target" label="Target kustom (bila dipilih)" :value="$params['custom_target'] ?? null" inputmode="decimal" />
                <x-ui.input name="as_of" type="date" label="Tanggal acuan" :value="$params['as_of'] ?? ($householdToday ?? now()->format('Y-m-d'))" />
                <x-ui.input name="selling_fee_percent" label="Fee penjualan (%)" :value="$params['selling_fee_percent'] ?? null" inputmode="decimal" />
                <x-ui.input name="fixed_selling_costs" label="Biaya jual tetap" :value="$params['fixed_selling_costs'] ?? null" inputmode="decimal" />
                <x-ui.input name="negotiation_margin_percent" label="Margin negosiasi (%)" :value="$params['negotiation_margin_percent'] ?? null" inputmode="decimal" />
                <x-ui.input name="price" label="Harga uji (untuk laba/rugi)" :value="$params['price'] ?? null" inputmode="decimal" />
                <div class="flex items-end"><x-ui.button>Hitung</x-ui.button></div>
            </form>
        </x-ui.card>

        @if ($error)<x-ui.alert type="error">{{ $error }}</x-ui.alert>@endif

        @if ($advice)
            <div class="grid gap-3 sm:grid-cols-3">
                <x-ui.card title="A. Nilai buku akuntansi"><p class="text-xl font-semibold"><x-ui.money :amount="$advice->bookValue" :currency="$currency" /></p><p class="text-xs text-slate-500">Biaya <x-ui.money :amount="$advice->acquisitionCost" :currency="$currency" /> dikurangi akumulasi <x-ui.money :amount="$advice->accumulatedDepreciation" :currency="$currency" /></p></x-ui.card>
                <x-ui.card title="B. Estimasi nilai pasar"><p class="text-xl font-semibold"><x-ui.money :amount="$advice->estimatedMarketValue" :currency="$currency" /></p><p class="text-xs text-slate-500">{{ $advice->marketBasis === 'valuation' ? 'Dari valuasi terakhir ('.\App\Shared\Support\Format::date($advice->marketReferenceDate).') yang dipeluruh' : 'Dari biaya perolehan dengan kurva peluruhan kategori dan faktor kondisi' }}</p></x-ui.card>
                <x-ui.card title="C. Harga jual minimum"><p class="text-xl font-semibold"><x-ui.money :amount="$advice->recommendedMinimumPrice" :currency="$currency" /></p><p class="text-xs text-slate-500">Target pemulihan <x-ui.money :amount="$advice->targetRecoveryValue" :currency="$currency" /> ({{ $advice->policy->label() }}) + biaya jual</p></x-ui.card>
            </div>
            <x-ui.card title="Rekomendasi">
                <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                    <div><dt class="text-slate-500">Harga pasang yang disarankan</dt><dd class="font-semibold"><x-ui.money :amount="$advice->suggestedListingPrice" :currency="$currency" /></dd></div>
                    <div><dt class="text-slate-500">Laba/rugi akuntansi di harga minimum</dt><dd class="font-semibold"><x-ui.money :amount="$advice->expectedGainLossAtMinimum" :currency="$currency" :signed="true" /></dd></div>
                    @if ($result['price'] !== null)<div><dt class="text-slate-500">Laba/rugi akuntansi di harga uji</dt><dd class="font-semibold"><x-ui.money :amount="$result['gain_loss_at_price']" :currency="$currency" :signed="true" /></dd></div>@endif
                </dl>
                <ul class="mt-3 list-inside list-disc space-y-1 text-sm text-slate-600">@foreach ($advice->notes as $n)<li>{{ $n }}</li>@endforeach</ul>
                <p class="mt-3 text-xs text-slate-500">Rumus: harga minimum = (target + biaya jual tetap) / (1 - fee%); harga pasang = harga minimum / (1 - margin negosiasi%). Ini perkiraan, bukan jaminan harga pasar.</p>
                <div class="mt-3 flex gap-2"><a href="{{ route('assets.show', $asset->id) }}" class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Kembali ke aset</a></div>
            </x-ui.card>
        @endif
    @endif
</x-layouts.app>
