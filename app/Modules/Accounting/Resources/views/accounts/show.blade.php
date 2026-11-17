<x-layouts.app :title="$ledger['account']['code'].' '.$ledger['account']['name']" :wide="true">
    @include('accounting::partials.nav')

    <x-ui.card title="Buku besar" subtitle="Tiap baris menautkan ke transaksi sumber (drill-down)">
        <x-slot:actions><a href="{{ route('finance.accounts.index') }}" class="text-sm text-brand-700 hover:underline">← Bagan akun</a></x-slot:actions>
        <form method="GET" class="mb-3 flex flex-wrap items-end gap-2 text-sm">
            <div><label for="from" class="field-label">Dari</label><input id="from" type="date" name="from" value="{{ $from }}" class="rounded-lg border-slate-300 text-sm"></div>
            <div><label for="to" class="field-label">Sampai</label><input id="to" type="date" name="to" value="{{ $to }}" class="rounded-lg border-slate-300 text-sm"></div>
            <x-ui.button variant="secondary">Terapkan</x-ui.button>
            @if ($canExport)
                <a class="btn btn-secondary" href="{{ route('finance.reports.ledger', ['account' => $ledger['account']['id'], 'format' => 'xlsx', 'from' => $from ?: null, 'to' => $to ?: null]) }}">Ekspor XLSX</a>
                <a class="btn btn-secondary" href="{{ route('finance.reports.ledger', ['account' => $ledger['account']['id'], 'format' => 'csv', 'from' => $from ?: null, 'to' => $to ?: null]) }}">Ekspor CSV</a>
            @endif
        </form>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Tanggal</th><th scope="col">Akun</th><th scope="col">Deskripsi</th><th scope="col" class="text-right">Debit</th><th scope="col" class="text-right">Kredit</th><th scope="col" class="text-right">Saldo</th></tr></thead>
                <tbody>
                    <tr class="bg-slate-50"><td colspan="5" class="py-1.5 font-medium">Saldo awal</td><td class="text-right"><x-ui.money :amount="$ledger['opening']" :currency="$currency" :signed="true" /></td></tr>
                    @foreach ($ledger['rows'] as $r)
                        <tr class="border-t border-slate-100">
                            <td class="py-1.5 whitespace-nowrap">{{ \App\Shared\Support\Format::date($r['date']) }}</td>
                            <td class="text-slate-600">{{ $r['account_code'] }}</td>
                            <td><a class="text-brand-700 hover:underline" href="{{ route('finance.transactions.show', $r['transaction_id']) }}">{{ $r['description'] }}</a>@if ($r['is_reversal'])<x-ui.badge color="red">pembalik</x-ui.badge>@endif</td>
                            <td class="text-right"><x-ui.money :amount="$r['debit']" :currency="$currency" /></td>
                            <td class="text-right"><x-ui.money :amount="$r['credit']" :currency="$currency" /></td>
                            <td class="text-right"><x-ui.money :amount="$r['balance']" :currency="$currency" :signed="true" /></td>
                        </tr>
                    @endforeach
                    <tr class="border-t-2 border-slate-300 font-semibold"><td colspan="3" class="py-1.5">Saldo akhir</td><td class="text-right"><x-ui.money :amount="$ledger['total_debit']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$ledger['total_credit']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$ledger['closing']" :currency="$currency" :signed="true" /></td></tr>
                </tbody>
            </table>
        </div>
    </x-ui.card>
</x-layouts.app>
