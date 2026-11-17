<x-layouts.app title="Anggaran vs realisasi" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card :subtitle="$report['from'].' s.d. '.$report['to']">
        <form method="GET" class="mb-4 flex flex-wrap items-end gap-2 text-sm">
            <div><label for="period_type" class="block text-xs text-slate-500">Jenis</label><select id="period_type" name="period_type" class="rounded-lg border-slate-300 text-sm"><option value="monthly" @selected($periodType === 'monthly')>Bulanan</option><option value="yearly" @selected($periodType === 'yearly')>Tahunan</option></select></div>
            <div><label for="date" class="block text-xs text-slate-500">Tanggal acuan</label><input id="date" type="date" name="date" value="{{ $date }}" class="rounded-lg border-slate-300 text-sm"></div>
            <x-ui.button variant="secondary">Terapkan</x-ui.button>
        </form>
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th class="py-2">Kategori</th><th class="text-right">Anggaran</th><th class="text-right">Realisasi</th><th class="text-right">Sisa</th><th class="text-right">%</th>@if ($canManage)<th></th>@endif</tr></thead>
            <tbody>
                @forelse ($report['rows'] as $r)
                    <tr class="border-t border-slate-100">
                        <td class="py-1.5">{{ $r['code'] }} {{ $r['name'] }}</td>
                        <td class="text-right"><x-ui.money :amount="$r['budget']" :currency="$currency" /></td>
                        <td class="text-right"><x-ui.money :amount="$r['actual']" :currency="$currency" /></td>
                        <td class="text-right"><x-ui.money :amount="$r['remaining']" :currency="$currency" :signed="true" /></td>
                        <td class="text-right"><x-ui.badge :color="['ok' => 'green', 'warning' => 'amber', 'over' => 'red', 'income' => 'blue'][$r['status']]">{{ $r['percent'] }}%</x-ui.badge></td>
                        @if ($canManage)<td class="text-right"><form method="POST" action="{{ route('finance.budgets.destroy', $r['budget_id']) }}">@csrf @method('DELETE')<button class="text-red-600 hover:underline">Hapus</button></form></td>@endif
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-6 text-center text-slate-500">Belum ada anggaran pada periode ini.</td></tr>
                @endforelse
                <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5">Total beban</td><td class="text-right"><x-ui.money :amount="$report['total_budget']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$report['total_actual']" :currency="$currency" /></td><td colspan="3"></td></tr>
            </tbody>
        </table>
    </x-ui.card>
    @if ($canManage)
        <x-ui.card title="Atur anggaran">
            <form method="POST" action="{{ route('finance.budgets.store') }}" class="grid gap-3 sm:grid-cols-5">
                @csrf
                <div class="space-y-1 sm:col-span-2"><label for="account_id" class="block text-sm font-medium text-slate-700">Kategori</label><select id="account_id" name="account_id" required class="block w-full rounded-lg border-slate-300 text-sm">@include('accounting::partials.account-options', ['accounts' => $categories, 'only' => ['income', 'expense']])</select></div>
                <div class="space-y-1"><label for="b_period_type" class="block text-sm font-medium text-slate-700">Jenis</label><select id="b_period_type" name="period_type" class="block w-full rounded-lg border-slate-300 text-sm"><option value="monthly">Bulanan</option><option value="yearly">Tahunan</option></select></div>
                <x-ui.input name="period_start" type="date" label="Periode (tanggal dalam periode)" :value="$date" required />
                <x-ui.input name="amount" label="Jumlah" inputmode="decimal" required />
                <div class="sm:col-span-5"><x-ui.button>Simpan anggaran</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif
</x-layouts.app>
