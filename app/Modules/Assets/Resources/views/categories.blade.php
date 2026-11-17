<x-layouts.app title="Kategori aset" :wide="true">
    @include('assets::partials.nav')

    <x-ui.card subtitle="Kategori bawaan berlaku untuk semua rumah tangga; kategori sendiri dapat ditambahkan.">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Kategori</th><th scope="col">Umur (bulan)</th><th scope="col">Metode</th><th scope="col" class="text-right">Residu %</th><th scope="col" class="text-right">Peluruhan pasar %/thn</th><th scope="col">Akun</th><th scope="col">Status</th><th scope="col"></th></tr></thead>
                <tbody>
                    @foreach ($categories as $c)
                        <tr class="border-t border-slate-100">
                            <td class="py-1.5">{{ $c->name }} @if ($c->household_id === null)<x-ui.badge>bawaan</x-ui.badge>@endif @if (! $c->is_depreciable)<x-ui.badge color="amber">tidak disusutkan</x-ui.badge>@endif</td>
                            <td>{{ $c->default_useful_life_months ?: '—' }}</td>
                            <td>{{ $methods[$c->default_method] ?? $c->default_method }}</td>
                            <td class="text-right">{{ rtrim(rtrim($c->salvage_percent, '0'), '.') ?: '0' }}</td>
                            <td class="text-right">{{ rtrim(rtrim($c->market_decay_percent, '0'), '.') ?: '0' }}</td>
                            <td>{{ $c->default_asset_account_code }}</td>
                            <td>{{ $c->is_active ? 'Aktif' : 'Nonaktif' }}</td>
                            <td class="text-right">@if ($canManage && $c->household_id === $householdId)<form method="POST" action="{{ route('assets.categories.toggle', $c->id) }}">@csrf<button class="text-brand-700 hover:underline">{{ $c->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button></form>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-ui.card>

    @if ($canManage)
        <x-ui.card title="Tambah kategori">
            <form method="POST" action="{{ route('assets.categories.store') }}" class="grid gap-3 sm:grid-cols-3">
                @csrf
                <x-ui.input name="name" label="Nama" maxlength="100" required />
                <x-ui.input name="default_useful_life_months" type="number" label="Umur manfaat bawaan (bulan)" min="0" max="1200" />
                <div class="space-y-1"><label for="default_method" class="field-label">Metode bawaan</label><select id="default_method" name="default_method" class="block w-full rounded-lg border-slate-300 text-sm">@foreach ($methods as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach</select></div>
                <x-ui.input name="salvage_percent" label="Residu (% dari biaya)" inputmode="decimal" />
                <x-ui.input name="market_decay_percent" label="Peluruhan nilai pasar (%/tahun)" inputmode="decimal" />
                <div class="space-y-1"><label for="default_asset_account_code" class="field-label">Akun aset bawaan</label><select id="default_asset_account_code" name="default_asset_account_code" class="block w-full rounded-lg border-slate-300 text-sm">@foreach ($accountCodes as $code => $name)<option value="{{ $code }}">{{ $code }} {{ $name }}</option>@endforeach</select></div>
                <label class="flex items-center gap-2 text-sm sm:col-span-3"><input type="hidden" name="is_depreciable" value="0"><input type="checkbox" name="is_depreciable" value="1" checked class="rounded border-slate-300"> Disusutkan (hilangkan centang untuk tanah, perhiasan, dsb.)</label>
                <div class="sm:col-span-3"><x-ui.button>Tambah kategori</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif
</x-layouts.app>
