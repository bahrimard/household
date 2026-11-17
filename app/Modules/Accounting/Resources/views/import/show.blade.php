@php
    $editable = in_array($batch->status, ['uploaded', 'previewed'], true);
    $statusLabels = ['valid' => 'Valid', 'duplicate' => 'Duplikat', 'error' => 'Galat', 'imported' => 'Diimpor', 'pending' => 'Menunggu'];
    $statusColors = ['valid' => 'green', 'duplicate' => 'amber', 'error' => 'red', 'imported' => 'blue', 'pending' => 'slate'];
@endphp
<x-layouts.app :title="'Impor: '.$batch->filename" :wide="true">
    @include('accounting::partials.nav')

    <x-ui.card title="Ringkasan batch">
        <x-slot:actions><a href="{{ route('finance.import.index') }}" class="text-sm text-brand-700 hover:underline">← Riwayat</a></x-slot:actions>
        <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-5">
            <div><dt class="text-slate-500">Status</dt><dd>{{ $batch->status }}</dd></div>
            <div><dt class="text-slate-500">Total baris</dt><dd>{{ $batch->total_rows }}</dd></div>
            <div><dt class="text-slate-500">Valid</dt><dd>{{ $batch->valid_rows }}</dd></div>
            <div><dt class="text-slate-500">Duplikat</dt><dd>{{ $batch->duplicate_rows }}</dd></div>
            <div><dt class="text-slate-500">Galat</dt><dd>{{ $batch->error_rows }}</dd></div>
        </dl>
        <p class="mt-2 break-all font-mono text-xs text-slate-500">ID batch: {{ $batch->id }}</p>
    </x-ui.card>

    @if ($editable)
        <x-ui.card title="1. Pemetaan kolom" subtitle="Cocokkan kolom berkas dengan kolom transaksi, lalu lihat pratinjau.">
            <form method="POST" action="{{ route('finance.import.map', $batch->id) }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @csrf
                @foreach ($fields as $field => $label)
                    <div class="space-y-1"><label for="map-{{ $field }}" class="block text-sm font-medium text-slate-700">{{ $label }}@if (in_array($field, ['date', 'amount'])) <span class="text-red-600">*</span>@endif</label>
                        <select id="map-{{ $field }}" name="mapping[{{ $field }}]" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">— tidak dipakai —</option>@foreach ($batch->headers as $h)<option value="{{ $h }}" @selected(($batch->mapping[$field] ?? null) === $h)>{{ $h }}</option>@endforeach</select></div>
                @endforeach
                <div class="space-y-1"><label for="default_account_id" class="block text-sm font-medium text-slate-700">Akun kas/bank bawaan</label>
                    <select id="default_account_id" name="default_account_id" class="block w-full rounded-lg border-slate-300 text-sm">@include('accounting::partials.account-options', ['accounts' => $accounts, 'only' => ['asset', 'liability'], 'selected' => $batch->options['default_account_id'] ?? ''])</select></div>
                <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-3"><x-ui.button>Lihat pratinjau</x-ui.button></div>
            </form>
            <p class="mt-2 text-xs text-slate-500">Tanpa kolom Tipe: jumlah negatif = pengeluaran, positif = pemasukan. Tanpa kolom Kategori: dipakai Pendapatan Lain (4900) / Beban Lain (5900).</p>
        </x-ui.card>
    @endif

    @if ($batch->status !== 'uploaded')
        <x-ui.card title="2. Pratinjau" subtitle="Hanya 200 baris pertama yang ditampilkan.">
            <x-slot:actions>
                <a href="{{ route('finance.import.errors', $batch->id) }}" class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Unduh laporan galat/duplikat</a>
            </x-slot:actions>
            <div class="mb-3 flex flex-wrap gap-2 text-sm">
                @foreach (['' => 'Semua', 'valid' => 'Valid', 'duplicate' => 'Duplikat', 'error' => 'Galat', 'imported' => 'Diimpor'] as $v => $l)
                    <a href="{{ route('finance.import.show', ['batch' => $batch->id, 'status' => $v ?: null]) }}" @class(['rounded-full px-3 py-1', 'bg-brand-600 text-white' => ($statusFilter ?? '') === $v, 'bg-slate-100' => ($statusFilter ?? '') !== $v])>{{ $l }}</a>
                @endforeach
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-slate-500"><th class="py-2">Baris</th><th>Status</th><th>Tanggal</th><th>Deskripsi</th><th>Tipe</th><th class="text-right">Jumlah</th><th>Catatan</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $r)
                            <tr class="border-t border-slate-100 align-top">
                                <td class="py-1.5">{{ $r->row_no }}</td>
                                <td><x-ui.badge :color="$statusColors[$r->status]">{{ $statusLabels[$r->status] }}</x-ui.badge></td>
                                <td class="whitespace-nowrap">{{ $r->parsed['occurred_on'] ?? '—' }}</td>
                                <td>{{ $r->parsed['description'] ?? implode(' | ', array_map('strval', $r->raw)) }}</td>
                                <td>{{ $r->parsed['type'] ?? '—' }}</td>
                                <td class="text-right">@isset($r->parsed['amount'])<x-ui.money :amount="$r->parsed['amount']" :currency="$currency" />@endisset</td>
                                <td class="text-xs text-red-700">{{ implode('; ', $r->errors ?? []) }}@if ($r->transaction_id) <a class="text-brand-700 hover:underline" href="{{ route('finance.transactions.show', $r->transaction_id) }}">transaksi</a>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.card>
    @endif

    @if ($batch->status === 'previewed')
        <x-ui.card title="3. Commit">
            <form method="POST" action="{{ route('finance.import.commit', $batch->id) }}" class="flex flex-wrap items-center gap-4">
                @csrf
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="include_duplicates" value="1"> Sertakan baris duplikat</label>
                <x-ui.button>Buat {{ $batch->valid_rows }} transaksi draf</x-ui.button>
            </form>
            <form method="POST" action="{{ route('finance.import.discard', $batch->id) }}" class="mt-3" onsubmit="return confirm('Buang batch ini?')">@csrf @method('DELETE')<button class="text-sm text-red-600 hover:underline">Buang batch</button></form>
        </x-ui.card>
    @elseif ($batch->status === 'committed')
        <x-ui.card title="Rollback" subtitle="Menghapus semua transaksi draf dari batch ini. Ditolak bila ada yang sudah diposting.">
            <form method="POST" action="{{ route('finance.import.rollback', $batch->id) }}" onsubmit="return confirm('Rollback batch ini?')">@csrf<x-ui.button variant="danger">Rollback batch</x-ui.button></form>
        </x-ui.card>
    @endif
</x-layouts.app>
