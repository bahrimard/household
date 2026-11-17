@php
    $typeLabel = \App\Modules\Accounting\Domain\TransactionType::from($t->type)->label();
    $statusLabel = ['posted' => 'Diposting', 'draft' => 'Draf', 'pending' => 'Menunggu persetujuan', 'voided' => 'Di-void'][$t->status];
    $statusColor = ['posted' => 'green', 'draft' => 'slate', 'pending' => 'amber', 'voided' => 'red'][$t->status];
    $actionLabels = [
        'finance.transaction.created' => 'Dibuat', 'finance.transaction.updated' => 'Diubah', 'finance.transaction.submitted' => 'Diajukan',
        'finance.transaction.returned' => 'Dikembalikan ke draf', 'finance.transaction.approved' => 'Disetujui', 'finance.transaction.posted' => 'Diposting',
        'finance.transaction.voided' => 'Di-void', 'finance.attachment.uploaded' => 'Lampiran ditambahkan', 'finance.attachment.deleted' => 'Lampiran dihapus',
        'finance.transaction.asset_linked' => 'Ditautkan ke aset',
    ];
@endphp
<x-layouts.app :title="$t->description" :wide="true">
    @include('accounting::partials.nav')

    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card title="Detail transaksi" class="lg:col-span-2">
            <x-slot:actions><x-ui.badge :color="$statusColor">{{ $statusLabel }}</x-ui.badge></x-slot:actions>
            <dl class="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                <div><dt class="text-slate-500">ID transaksi</dt><dd class="break-all font-mono text-xs">{{ $t->id }}</dd></div>
                <div><dt class="text-slate-500">Tanggal</dt><dd>{{ \App\Shared\Support\Format::date($t->occurred_on) }}</dd></div>
                <div><dt class="text-slate-500">Tipe</dt><dd>{{ $typeLabel }}</dd></div>
                <div><dt class="text-slate-500">Jumlah</dt><dd class="font-semibold"><x-ui.money :amount="$t->amount" :currency="trim($t->currency)" /></dd></div>
                @if ($t->from_account_id)<div><dt class="text-slate-500">Dari akun</dt><dd>{{ $accountNames[$t->from_account_id] ?? '—' }}</dd></div>@endif
                @if ($t->to_account_id)<div><dt class="text-slate-500">Ke akun</dt><dd>{{ $accountNames[$t->to_account_id] ?? '—' }}</dd></div>@endif
                @if ($t->category_account_id)<div><dt class="text-slate-500">Kategori</dt><dd>{{ $accountNames[$t->category_account_id] ?? '—' }}</dd></div>@endif
                @if ($personName)<div><dt class="text-slate-500">Anggota</dt><dd>{{ $personName }}</dd></div>@endif
                @if ($counterparty)<div><dt class="text-slate-500">Lawan transaksi</dt><dd>{{ $counterparty->name }}</dd></div>@endif
                @if ($t->payment_method)<div><dt class="text-slate-500">Metode</dt><dd>{{ $t->payment_method }}</dd></div>@endif
                @if ($t->reference_no)<div><dt class="text-slate-500">Referensi</dt><dd>{{ $t->reference_no }}</dd></div>@endif
                @if ($t->import_batch_id)<div><dt class="text-slate-500">Batch impor</dt><dd><a class="text-brand-700 hover:underline" href="{{ route('finance.import.show', $t->import_batch_id) }}">Lihat batch</a></dd></div>@endif
                @if ($t->asset_id)<div><dt class="text-slate-500">Aset terkait</dt><dd class="break-all font-mono text-xs">{{ $t->asset_id }}</dd></div>@endif
                @if ($t->notes)<div class="sm:col-span-2"><dt class="text-slate-500">Catatan</dt><dd class="whitespace-pre-line">{{ $t->notes }}</dd></div>@endif
                @if ($t->status === 'voided')<div class="sm:col-span-2"><dt class="text-slate-500">Alasan void</dt><dd class="whitespace-pre-line">{{ $t->void_reason }}</dd></div>@endif
            </dl>

            <div class="mt-4 flex flex-wrap gap-2">
                @if ($t->status === 'posted' && $t->type === 'purchase' && ! $t->asset_id && Route::has('assets.create'))
                    <a href="{{ route('assets.create', ['mode' => 'register', 'transaction' => $t->id]) }}" class="inline-flex items-center rounded-lg bg-white px-4 py-2 text-sm font-medium text-slate-700 ring-1 ring-slate-300 hover:bg-slate-50">Daftarkan sebagai aset</a>
                @endif
                @if ($t->status === 'draft' && $can['record'])
                    <a href="{{ route('finance.transactions.edit', $t->id) }}" class="rounded-lg bg-white px-3 py-2 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Ubah draf</a>
                    <form method="POST" action="{{ route('finance.transactions.submit', $t->id) }}">@csrf<x-ui.button variant="secondary">Ajukan persetujuan</x-ui.button></form>
                    <form method="POST" action="{{ route('finance.transactions.destroy', $t->id) }}" onsubmit="return confirm('Hapus draf ini?')">@csrf @method('DELETE')<x-ui.button variant="danger">Hapus draf</x-ui.button></form>
                @endif
                @if ($t->status === 'pending')
                    @if ($can['record'])<form method="POST" action="{{ route('finance.transactions.return', $t->id) }}">@csrf<x-ui.button variant="secondary">Kembalikan ke draf</x-ui.button></form>@endif
                    @if ($can['approve'] && $t->approved_by === null)<form method="POST" action="{{ route('finance.transactions.approve', $t->id) }}">@csrf<x-ui.button variant="secondary">Setujui</x-ui.button></form>@endif
                @endif
                @if (in_array($t->status, ['draft', 'pending'], true) && $can['post'])
                    <form method="POST" action="{{ route('finance.transactions.post', $t->id) }}">@csrf<x-ui.button>Posting ke buku besar</x-ui.button></form>
                @endif
            </div>

            @if ($t->status === 'posted' && $can['post'])
                <form method="POST" action="{{ route('finance.transactions.void', $t->id) }}" class="mt-4 space-y-2 rounded-lg border border-red-200 bg-red-50 p-3" onsubmit="return confirm('Void transaksi ini? Jurnal pembalik akan dibuat.')">
                    @csrf
                    <label for="reason" class="block text-sm font-medium text-red-900">Void transaksi (membuat jurnal pembalik; transaksi asli tidak diubah)</label>
                    <input id="reason" name="reason" required maxlength="1000" placeholder="Alasan pembatalan" class="block w-full rounded-lg border-red-300 text-sm">
                    <x-ui.button variant="danger">Void transaksi</x-ui.button>
                </form>
            @endif
        </x-ui.card>

        <x-ui.card title="Riwayat audit">
            <ol class="space-y-2 text-sm">
                @forelse ($history as $h)
                    <li><span class="font-medium">{{ $actionLabels[$h['action']] ?? $h['action'] }}</span><div class="text-xs text-slate-500">{{ \App\Shared\Support\Format::date($h['at'], 'd M Y H:i') }}</div></li>
                @empty
                    <li class="text-slate-500">Belum ada riwayat.</li>
                @endforelse
            </ol>
        </x-ui.card>
    </div>

    @if ($t->status === 'draft' && $t->is_advanced)
        <x-ui.card title="Baris jurnal (draf)">
            <table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th>Akun</th><th class="text-right">Debit</th><th class="text-right">Kredit</th></tr></thead><tbody>
                @foreach ($draftLines as $l)<tr class="border-t border-slate-100"><td class="py-1">{{ $accountNames[$l->account_id] ?? '—' }}</td><td class="text-right"><x-ui.money :amount="$l->debit" :currency="trim($t->currency)" /></td><td class="text-right"><x-ui.money :amount="$l->credit" :currency="trim($t->currency)" /></td></tr>@endforeach
            </tbody></table>
        </x-ui.card>
    @endif

    @foreach ($journal as $entry)
        <x-ui.card :title="($entry['is_reversal'] ? 'Jurnal pembalik · ' : 'Jurnal · ').\App\Shared\Support\Format::date($entry['date'])" :subtitle="$entry['description']">
            <p class="mb-2 break-all font-mono text-xs text-slate-500">ID jurnal: {{ $entry['id'] }}</p>
            <table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th>Akun</th><th class="text-right">Debit</th><th class="text-right">Kredit</th></tr></thead><tbody>
                @foreach ($entry['lines'] as $l)
                    <tr class="border-t border-slate-100"><td class="py-1"><a class="hover:underline" href="{{ route('finance.accounts.show', $l->account_id) }}">{{ $accountNames[$l->account_id] ?? '—' }}</a></td><td class="text-right"><x-ui.money :amount="$l->debit" :currency="trim($t->currency)" /></td><td class="text-right"><x-ui.money :amount="$l->credit" :currency="trim($t->currency)" /></td></tr>
                @endforeach
            </tbody></table>
        </x-ui.card>
    @endforeach

    <x-ui.card title="Lampiran" subtitle="PDF, JPEG, PNG, atau WebP (maks. 5 MB)">
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($attachments as $a)
                <li class="flex items-center justify-between gap-2 py-2">
                    <a class="text-brand-700 hover:underline" href="{{ route('finance.transactions.attachments.download', [$t->id, $a->id]) }}">{{ $a->original_name }}</a>
                    <span class="flex items-center gap-2 text-xs text-slate-500">{{ number_format($a->size_bytes / 1024, 0, ',', '.') }} KB
                        @if (in_array($t->status, ['draft', 'pending'], true) && $can['record'])
                            <form method="POST" action="{{ route('finance.transactions.attachments.destroy', [$t->id, $a->id]) }}">@csrf @method('DELETE')<button class="text-red-600 hover:underline">Hapus</button></form>
                        @endif
                    </span>
                </li>
            @empty
                <li class="py-2 text-slate-500">Belum ada lampiran.</li>
            @endforelse
        </ul>
        @if ($can['record'] && $t->status !== 'voided')
            <form method="POST" action="{{ route('finance.transactions.attachments.store', $t->id) }}" enctype="multipart/form-data" class="mt-3 flex flex-wrap items-end gap-2">
                @csrf
                <div><label for="file" class="block text-xs text-slate-500">Tambah lampiran</label><input id="file" type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp" required class="text-sm"></div>
                <x-ui.button variant="secondary">Unggah</x-ui.button>
            </form>
        @endif
    </x-ui.card>
</x-layouts.app>
