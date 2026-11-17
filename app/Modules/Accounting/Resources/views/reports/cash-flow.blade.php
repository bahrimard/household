<x-layouts.app title="Arus kas" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card subtitle="Dari entri jurnal yang menyentuh akun kas/bank/e-wallet. Transfer antar akun kas diabaikan.">
        <x-slot:actions>@if ($canExport)@include('accounting::partials.export-links', ['route' => 'finance.reports.cash-flow', 'query' => ['view' => 'custom', 'from' => $period->from, 'to' => $period->to], 'formats' => ['xlsx', 'csv']])@endif</x-slot:actions>
        <div class="mb-4">@include('accounting::partials.period-picker', ['period' => $period, 'action' => route('finance.reports.cash-flow')])</div>
        <table class="w-full text-sm">
            <tbody>
                <tr class="font-semibold"><td class="py-1.5">Saldo kas awal</td><td class="text-right"><x-ui.money :amount="$cf['opening']" :currency="$currency" :signed="true" /></td></tr>
                @foreach (['operating' => 'Aktivitas operasional', 'investing' => 'Aktivitas investasi (aset)', 'financing' => 'Aktivitas pendanaan (kewajiban/ekuitas)'] as $key => $label)
                    <tr class="border-t border-slate-200 bg-slate-50"><td colspan="2" class="py-1.5 font-medium">{{ $label }}</td></tr>
                    @forelse ($cf['sections'][$key]['items'] as $i)
                        <tr class="border-t border-slate-100"><td class="py-1.5 pl-4"><a class="hover:underline" href="{{ route('finance.accounts.show', $i['account_id']) }}">{{ $i['code'] }} {{ $i['name'] }}</a></td><td class="text-right"><x-ui.money :amount="$i['amount']" :currency="$currency" :signed="true" /></td></tr>
                    @empty
                        <tr><td colspan="2" class="py-1.5 pl-4 text-slate-500">Tidak ada.</td></tr>
                    @endforelse
                    <tr class="font-medium"><td class="py-1.5 pl-4">Subtotal</td><td class="text-right"><x-ui.money :amount="$cf['sections'][$key]['total']" :currency="$currency" :signed="true" /></td></tr>
                @endforeach
                <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5">Arus kas bersih (masuk <x-ui.money :amount="$cf['inflow']" :currency="$currency" /> − keluar <x-ui.money :amount="$cf['outflow']" :currency="$currency" />)</td><td class="text-right"><x-ui.money :amount="$cf['net']" :currency="$currency" :signed="true" /></td></tr>
                <tr class="font-semibold"><td class="py-1.5">Saldo kas akhir</td><td class="text-right"><x-ui.money :amount="$cf['closing']" :currency="$currency" :signed="true" /></td></tr>
            </tbody>
        </table>
        <p class="mt-3 text-xs text-slate-500">{{ $cf['ignored_entries'] }} entri net-nol terhadap kas (mis. transfer antar kas) diabaikan.</p>
    </x-ui.card>
</x-layouts.app>
