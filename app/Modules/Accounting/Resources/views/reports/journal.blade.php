<x-layouts.app title="Jurnal umum" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card subtitle="Maksimal 1.000 baris ditampilkan; gunakan ekspor untuk data lengkap.">
        <x-slot:actions>@if ($canExport)@include('accounting::partials.export-links', ['route' => 'finance.reports.journal', 'query' => ['view' => 'custom', 'from' => $period->from, 'to' => $period->to], 'formats' => ['xlsx', 'csv']])@endif</x-slot:actions>
        <div class="mb-4">@include('accounting::partials.period-picker', ['period' => $period, 'action' => route('finance.reports.journal')])</div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Tanggal</th><th scope="col">Transaksi</th><th scope="col">Akun</th><th scope="col" class="text-right">Debit</th><th scope="col" class="text-right">Kredit</th></tr></thead>
                <tbody>
                    @foreach ($rows as $r)
                        <tr class="border-t border-slate-100"><td class="py-1.5 whitespace-nowrap">{{ \App\Shared\Support\Format::date($r['date']) }}</td>
                            <td><a class="text-brand-700 hover:underline" href="{{ route('finance.transactions.show', $r['transaction_id']) }}">{{ $r['description'] }}</a>@if ($r['is_reversal']) <x-ui.badge color="red">pembalik</x-ui.badge>@endif</td>
                            <td>{{ $r['account_code'] }} {{ $r['account_name'] }}</td>
                            <td class="text-right"><x-ui.money :amount="$r['debit']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$r['credit']" :currency="$currency" /></td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-ui.card>
</x-layouts.app>
