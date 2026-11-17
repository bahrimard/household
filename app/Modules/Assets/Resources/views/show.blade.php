@php
    $statusLabels = ['active' => 'Aktif', 'sold' => 'Terjual', 'disposed' => 'Dilepas', 'written_off' => 'Dihapuskan'];
    $statusColors = ['active' => 'green', 'sold' => 'blue', 'disposed' => 'slate', 'written_off' => 'red'];
    $methodLabel = $methods[$asset->depreciation_method] ?? $asset->depreciation_method;
@endphp
<x-layouts.app :title="$asset->name" :wide="true">
    @include('assets::partials.nav')

    <x-ui.card>
        <x-slot:actions>
            @if ($canManage)<button type="button" class="btn btn-primary" command="show-modal" commandfor="dlg-asset-edit"><x-ui.icon name="pencil" size="h-4 w-4" /> Ubah data</button>@endif
            <a href="{{ route('assets.advisor', $asset->id) }}" class="btn btn-secondary">Asisten harga jual</a>
            @if ($canDispose)<a href="{{ route('assets.dispose.create', $asset->id) }}" class="btn btn-danger">Jual / lepas aset</a>@endif
            <a href="{{ route('assets.schedule.export', [$asset->id, 'format' => 'xlsx']) }}" class="btn btn-secondary">Ekspor jadwal</a>
        </x-slot:actions>
        <div class="mb-3 flex flex-wrap items-center gap-2">
            <x-ui.badge :color="$statusColors[$asset->status]">{{ $statusLabels[$asset->status] }}</x-ui.badge>
            <x-ui.badge>{{ $category?->name ?? 'Kategori' }}</x-ui.badge>
            @if ($asset->classification === 'private')<x-ui.badge color="amber">Privat</x-ui.badge>@endif
            @if ($asset->acquisition_transaction_id)<a class="text-sm text-brand-700 hover:underline" href="{{ route('finance.transactions.show', $asset->acquisition_transaction_id) }}">Transaksi perolehan</a>@endif
        </div>
        <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
            <div><dt class="text-slate-500">Biaya perolehan</dt><dd class="font-semibold"><x-ui.money :amount="$asset->acquisition_cost" :currency="$asset->currency" /></dd></div>
            <div><dt class="text-slate-500">Akumulasi penyusutan (per {{ \App\Shared\Support\Format::date($today) }})</dt><dd class="font-semibold">@if ($book)<x-ui.money :amount="$book['accumulated']" :currency="$asset->currency" />@else — @endif</dd></div>
            <div><dt class="text-slate-500">Nilai buku</dt><dd class="font-semibold">@if ($book)<x-ui.money :amount="$book['book_value']" :currency="$asset->currency" />@else — @endif</dd></div>
            <div><dt class="text-slate-500">Nilai residu</dt><dd><x-ui.money :amount="$asset->salvage_value" :currency="$asset->currency" /></dd></div>
            <div><dt class="text-slate-500">Tanggal perolehan</dt><dd>{{ \App\Shared\Support\Format::date($asset->acquisition_date) }}</dd></div>
            <div><dt class="text-slate-500">Umur manfaat</dt><dd>{{ $asset->is_depreciable ? $asset->useful_life_months.' bulan' : 'Tidak disusutkan' }}</dd></div>
            <div><dt class="text-slate-500">Metode</dt><dd>{{ $asset->is_depreciable ? $methodLabel : '—' }}</dd></div>
            <div><dt class="text-slate-500">Kondisi</dt><dd>{{ $conditions[$asset->condition] ?? $asset->condition }}</dd></div>
            <div><dt class="text-slate-500">No. seri</dt><dd>{{ $asset->serial_number ?: '—' }}</dd></div>
            <div><dt class="text-slate-500">Lokasi</dt><dd>{{ $asset->location ?: '—' }}</dd></div>
            <div><dt class="text-slate-500">Garansi sampai</dt><dd>{{ \App\Shared\Support\Format::date($asset->warranty_until) }}</dd></div>
            <div><dt class="text-slate-500">Biaya pemeliharaan</dt><dd><x-ui.money :amount="$maintenanceTotal" :currency="$asset->currency" /></dd></div>
        </dl>
        @if ($asset->description)<p class="mt-3 whitespace-pre-line text-sm text-slate-700">{{ $asset->description }}</p>@endif
        <p class="mt-3 text-xs text-slate-500">Nilai buku adalah angka akuntansi, bukan harga pasar. Lihat Asisten harga jual untuk estimasi nilai pasar.</p>
    </x-ui.card>

    @if ($disposal)
        <x-ui.card title="Pelepasan aset">
            <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                <div><dt class="text-slate-500">Tanggal</dt><dd>{{ \App\Shared\Support\Format::date($disposal->disposed_on) }}</dd></div>
                <div><dt class="text-slate-500">Harga jual</dt><dd><x-ui.money :amount="$disposal->proceeds" :currency="$asset->currency" /></dd></div>
                <div><dt class="text-slate-500">Biaya penjualan</dt><dd><x-ui.money :amount="$disposal->selling_costs" :currency="$asset->currency" /></dd></div>
                <div><dt class="text-slate-500">Nilai buku saat dilepas</dt><dd><x-ui.money :amount="$disposal->book_value_at_disposal" :currency="$asset->currency" /></dd></div>
                <div><dt class="text-slate-500">Laba / rugi</dt><dd class="font-semibold"><x-ui.money :amount="$disposal->gain_loss" :currency="$asset->currency" :signed="true" /></dd></div>
                <div><dt class="text-slate-500">Pembeli</dt><dd>{{ $disposal->counterparty ?: '—' }}</dd></div>
                @if ($disposal->transaction_id)<div><dt class="text-slate-500">Transaksi</dt><dd><a class="text-brand-700 hover:underline" href="{{ route('finance.transactions.show', $disposal->transaction_id) }}">Lihat jurnal pelepasan</a></dd></div>@endif
            </dl>
        </x-ui.card>
    @endif

    @if ($canManage)
        <x-ui.dialog id="dlg-asset-edit" title="Ubah data aset" subtitle="{{ $asset->name }}" class="ui-dialog-wide" :open="$errors->any() && old('_dialog') === 'asset-edit'">
        <form method="POST" action="{{ route('assets.update', $asset->id) }}" class="form-grid">
            @csrf @method('PUT')
            <input type="hidden" name="_dialog" value="asset-edit">
            <x-ui.input name="name" label="Nama" :value="$asset->name" maxlength="150" required />
            <x-ui.input name="serial_number" label="Nomor seri" :value="$asset->serial_number" maxlength="100" />
            <x-ui.input name="location" label="Lokasi" :value="$asset->location" maxlength="150" />
            <div class="space-y-1"><label for="condition" class="field-label">Kondisi</label><select id="condition" name="condition" class="block w-full rounded-lg border-slate-300 text-sm">@foreach ($conditions as $v => $l)<option value="{{ $v }}" @selected($asset->condition === $v)>{{ $l }}</option>@endforeach</select></div>
            <x-ui.input name="warranty_until" type="date" label="Garansi sampai" :value="$asset->warranty_until?->format('Y-m-d')" />
            <div class="space-y-1"><label for="classification" class="field-label">Visibilitas</label><select id="classification" name="classification" class="block w-full rounded-lg border-slate-300 text-sm"><option value="shared" @selected($asset->classification === 'shared')>Dibagikan</option><option value="private" @selected($asset->classification === 'private')>Privat</option></select></div>
            <div class="span-all"><x-ui.textarea name="description" label="Deskripsi" :value="$asset->description" :rows="2" /></div>
            <div class="span-all"><x-ui.textarea name="notes" label="Catatan" :value="$asset->notes" :rows="2" /></div>
            <div class="span-all"><div class="ui-dialog__foot"><button type="submit" formmethod="dialog" formnovalidate class="btn btn-secondary">Batal</button><x-ui.button><x-ui.icon name="check" size="h-4 w-4" /> Simpan perubahan</x-ui.button></div></div>
        </form>
        </x-ui.dialog>
    @endif

    <x-ui.card title="Kepemilikan" subtitle="Terpisah dari keanggotaan rumah tangga. Tanpa pemilik = milik bersama.">
        @if ($owners->isEmpty())
            <p class="text-sm text-slate-600">Milik bersama rumah tangga.</p>
        @else
            <ul class="text-sm">@foreach ($owners as $o)<li>{{ $ownerNames[$o->person_id]->fullName ?? 'Anggota' }}: {{ rtrim(rtrim($o->ownership_percent, '0'), '.') }}%</li>@endforeach</ul>
        @endif
        @if ($canManage)
            <form method="POST" action="{{ route('assets.owners', $asset->id) }}" class="mt-3 grid gap-2 sm:grid-cols-3">
                @csrf @method('PUT')
                @foreach ($members as $m)
                    <div class="flex items-center gap-2">
                        <label for="own_{{ $m->id }}" class="min-w-0 flex-1 truncate text-sm">{{ $m->fullName }}</label>
                        <input id="own_{{ $m->id }}" name="owner_percent[{{ $m->id }}]" inputmode="decimal" placeholder="%" value="{{ rtrim(rtrim((string) ($owners->firstWhere('person_id', $m->id)?->ownership_percent ?? ''), '0'), '.') }}" class="w-24 rounded-lg border-slate-300 text-sm">
                    </div>
                @endforeach
                <div class="sm:col-span-3"><x-ui.button variant="secondary">Simpan kepemilikan (total harus 100%)</x-ui.button></div>
            </form>
        @endif
    </x-ui.card>

    <x-ui.card title="Jadwal penyusutan" subtitle="{{ $schedule->count() }} periode">
        @if ($schedule->isEmpty())
            <p class="text-sm text-slate-600">Aset ini tidak disusutkan atau tidak memiliki jadwal.</p>
        @else
            <div class="max-h-96 overflow-auto">
                <table class="w-full text-sm">
                    <thead class="sticky top-0 bg-white"><tr class="text-left text-slate-500"><th scope="col" class="py-2">#</th><th scope="col">Periode</th><th scope="col" class="text-right">Penyusutan</th><th scope="col" class="text-right">Akumulasi</th><th scope="col" class="text-right">Nilai buku</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                        @foreach ($schedule as $s)
                            <tr class="border-t border-slate-100">
                                <td class="py-1.5">{{ $s->period_no }}</td>
                                <td class="whitespace-nowrap">{{ \App\Shared\Support\Format::date($s->period_start, 'M Y') }}</td>
                                <td class="text-right"><x-ui.money :amount="$s->amount" :currency="$asset->currency" /></td>
                                <td class="text-right"><x-ui.money :amount="$s->accumulated" :currency="$asset->currency" /></td>
                                <td class="text-right"><x-ui.money :amount="$s->book_value_after" :currency="$asset->currency" /></td>
                                <td><x-ui.badge :color="['posted' => 'green', 'scheduled' => 'slate', 'skipped' => 'amber'][$s->status]">{{ ['posted' => 'Diposting', 'scheduled' => 'Terjadwal', 'skipped' => 'Dilewati'][$s->status] }}</x-ui.badge>@if ($s->skip_reason)<div class="text-xs text-amber-700">{{ $s->skip_reason }}</div>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if ($canManage && $asset->isActive() && $asset->is_depreciable)
            <form method="POST" action="{{ route('assets.revise', $asset->id) }}" class="mt-4 grid gap-3 border-t border-slate-100 pt-4 sm:grid-cols-4">
                @csrf
                <p class="text-sm font-medium sm:col-span-4">Revisi estimasi (berlaku ke periode berikutnya; riwayat tidak berubah)</p>
                <x-ui.input name="useful_life_months" type="number" label="Umur manfaat total (bulan)" :value="$asset->useful_life_months" min="1" max="1200" required />
                <x-ui.input name="salvage_value" label="Nilai residu" :value="$asset->salvage_value" inputmode="decimal" />
                <div class="space-y-1"><label for="rev_method" class="field-label">Metode</label><select id="rev_method" name="depreciation_method" class="block w-full rounded-lg border-slate-300 text-sm">@foreach ($methods as $v => $l)<option value="{{ $v }}" @selected($asset->depreciation_method === $v)>{{ $l }}</option>@endforeach</select></div>
                <div class="flex items-end"><x-ui.button variant="secondary">Revisi estimasi</x-ui.button></div>
            </form>
        @endif
    </x-ui.card>

    <x-ui.card title="Valuasi">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Tanggal</th><th scope="col">Jenis</th><th scope="col" class="text-right">Nilai</th><th scope="col">Sumber</th></tr></thead>
            <tbody>
                @forelse ($valuations as $v)
                    <tr class="border-t border-slate-100"><td class="py-1.5">{{ \App\Shared\Support\Format::date($v->valued_on) }}</td><td>{{ $valuationTypes[$v->type] }}</td><td class="text-right"><x-ui.money :amount="$v->amount" :currency="$asset->currency" /></td><td>{{ $v->source ?: '—' }}</td></tr>
                @empty
                    <tr><td colspan="4" class="py-4 text-center text-slate-500">Belum ada valuasi.</td></tr>
                @endforelse
            </tbody>
        </table>
        @if ($canValuate)
            <form method="POST" action="{{ route('assets.valuations.store', $asset->id) }}" class="mt-4 grid gap-3 border-t border-slate-100 pt-4 sm:grid-cols-5">
                @csrf
                <x-ui.input name="valued_on" type="date" label="Tanggal" :value="$today" required />
                <div class="space-y-1"><label for="val_type" class="field-label">Jenis</label><select id="val_type" name="type" class="block w-full rounded-lg border-slate-300 text-sm">@foreach ($valuationTypes as $v => $l)<option value="{{ $v }}" @selected($v === 'market')>{{ $l }}</option>@endforeach</select></div>
                <x-ui.input name="amount" label="Nilai" inputmode="decimal" required />
                <x-ui.input name="source" label="Sumber" maxlength="150" />
                <div class="flex items-end"><x-ui.button variant="secondary">Catat valuasi</x-ui.button></div>
            </form>
        @endif
    </x-ui.card>

    <x-ui.card title="Pemeliharaan">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Tanggal</th><th scope="col">Pekerjaan</th><th scope="col">Vendor</th><th scope="col" class="text-right">Biaya</th><th scope="col">Berikutnya</th></tr></thead>
            <tbody>
                @forelse ($maintenance as $m)
                    <tr class="border-t border-slate-100"><td class="py-1.5">{{ \App\Shared\Support\Format::date($m->performed_on) }}</td><td>{{ $m->description }}</td><td>{{ $m->vendor ?: '—' }}</td><td class="text-right"><x-ui.money :amount="$m->cost" :currency="$asset->currency" /></td><td>{{ \App\Shared\Support\Format::date($m->next_due_on) }}</td></tr>
                @empty
                    <tr><td colspan="5" class="py-4 text-center text-slate-500">Belum ada catatan pemeliharaan.</td></tr>
                @endforelse
            </tbody>
        </table>
        @if ($canManage)
            <form method="POST" action="{{ route('assets.maintenance.store', $asset->id) }}" class="mt-4 grid gap-3 border-t border-slate-100 pt-4 sm:grid-cols-3">
                @csrf
                <x-ui.input name="performed_on" type="date" label="Tanggal" :value="$today" required />
                <div class="sm:col-span-2"><x-ui.input name="description" label="Pekerjaan" maxlength="500" required /></div>
                <x-ui.input name="cost" label="Biaya" inputmode="decimal" />
                <x-ui.input name="vendor" label="Vendor" maxlength="150" />
                <x-ui.input name="next_due_on" type="date" label="Jadwal berikutnya" />
                <div class="sm:col-span-2"><x-ui.input name="transaction_id" label="Tautkan transaksi biaya (ID, opsional)" help="Transaksi pengeluaran yang sudah diposting; tidak membuat jurnal baru." /></div>
                <div class="flex items-end"><x-ui.button variant="secondary">Simpan catatan</x-ui.button></div>
            </form>
        @endif
    </x-ui.card>

    <x-ui.card title="Riwayat">
        <ul class="space-y-1 text-sm">@foreach ($history as $e)<li><span class="text-slate-500">{{ \App\Shared\Support\Format::date($e['date']) }}</span> · {{ $e['text'] }}</li>@endforeach</ul>
    </x-ui.card>
</x-layouts.app>
