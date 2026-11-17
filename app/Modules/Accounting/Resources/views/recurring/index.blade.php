<x-layouts.app title="Transaksi berulang" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card subtitle="Dijalankan otomatis setiap hari. Tanpa 'posting otomatis', hasilnya berupa draf untuk ditinjau.">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Nama</th><th>Jadwal</th><th class="text-right">Jumlah</th><th>Berikutnya</th><th>Status</th>@if ($canRecord)<th></th>@endif</tr></thead>
            <tbody>
                @forelse ($items as $i)
                    <tr class="border-t border-slate-100">
                        <td class="py-2"><div class="font-medium">{{ $i->name }}</div><div class="text-xs text-slate-500">{{ $i->type }} · {{ $i->auto_post ? 'posting otomatis' : 'draf' }}</div></td>
                        <td>setiap {{ $i->interval_n }} {{ ['daily' => 'hari', 'weekly' => 'minggu', 'monthly' => 'bulan', 'yearly' => 'tahun'][$i->frequency] }}</td>
                        <td class="text-right"><x-ui.money :amount="$i->amount" :currency="trim($i->currency)" /></td>
                        <td>{{ $i->next_run_on ? \App\Shared\Support\Format::date($i->next_run_on) : '—' }}</td>
                        <td><x-ui.badge :color="$i->is_active ? 'green' : 'slate'">{{ $i->is_active ? 'Aktif' : 'Dijeda' }}</x-ui.badge></td>
                        @if ($canRecord)
                            <td class="flex justify-end gap-2 py-1">
                                <form method="POST" action="{{ route('finance.recurring.toggle', $i->id) }}">@csrf<input type="hidden" name="active" value="{{ $i->is_active ? 0 : 1 }}"><x-ui.button variant="secondary">{{ $i->is_active ? 'Jeda' : 'Aktifkan' }}</x-ui.button></form>
                                <form method="POST" action="{{ route('finance.recurring.destroy', $i->id) }}" onsubmit="return confirm('Hapus?')">@csrf @method('DELETE')<x-ui.button variant="danger">Hapus</x-ui.button></form>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-6 text-center text-slate-500">Belum ada transaksi berulang.</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-ui.card>
    @if ($canRecord)
        <x-ui.card title="Tambah transaksi berulang">
            <form method="POST" action="{{ route('finance.recurring.store') }}" class="grid gap-3 sm:grid-cols-3" x-data="{ type: 'expense' }">
                @csrf
                <x-ui.input name="name" label="Nama" maxlength="150" required />
                <div class="space-y-1"><label for="r_type" class="block text-sm font-medium text-slate-700">Tipe</label><select id="r_type" name="type" x-model="type" class="block w-full rounded-lg border-slate-300 text-sm"><option value="expense">Pengeluaran</option><option value="income">Pemasukan</option><option value="transfer">Transfer</option></select></div>
                <x-ui.input name="amount" label="Jumlah" inputmode="decimal" required />
                <div class="space-y-1" x-show="type !== 'income'"><label for="r_from" class="block text-sm font-medium text-slate-700">Dari akun</label><select id="r_from" name="from_account_id" :disabled="type === 'income'" class="block w-full rounded-lg border-slate-300 text-sm">@include('accounting::partials.account-options', ['accounts' => $accounts, 'only' => ['asset', 'liability']])</select></div>
                <div class="space-y-1" x-show="type !== 'expense'"><label for="r_to" class="block text-sm font-medium text-slate-700">Ke akun</label><select id="r_to" name="to_account_id" :disabled="type === 'expense'" class="block w-full rounded-lg border-slate-300 text-sm">@include('accounting::partials.account-options', ['accounts' => $accounts, 'only' => ['asset', 'liability']])</select></div>
                <div class="space-y-1" x-show="type !== 'transfer'"><label for="r_cat" class="block text-sm font-medium text-slate-700">Kategori</label><select id="r_cat" name="category_account_id" :disabled="type === 'transfer'" class="block w-full rounded-lg border-slate-300 text-sm">@include('accounting::partials.account-options', ['accounts' => $accounts, 'only' => ['income', 'expense']])</select></div>
                <x-ui.input name="description" label="Deskripsi transaksi" maxlength="500" />
                <div class="space-y-1"><label for="r_freq" class="block text-sm font-medium text-slate-700">Frekuensi</label><select id="r_freq" name="frequency" class="block w-full rounded-lg border-slate-300 text-sm"><option value="monthly">Bulanan</option><option value="weekly">Mingguan</option><option value="daily">Harian</option><option value="yearly">Tahunan</option></select></div>
                <x-ui.input name="interval_n" type="number" label="Setiap (interval)" value="1" min="1" max="366" />
                <x-ui.input name="start_date" type="date" label="Mulai" required />
                <x-ui.input name="end_date" type="date" label="Berakhir (opsional)" />
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="auto_post" value="1"> Posting otomatis</label>
                <div class="sm:col-span-3"><x-ui.button>Simpan</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif
</x-layouts.app>
