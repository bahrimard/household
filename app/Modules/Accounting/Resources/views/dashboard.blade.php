<x-layouts.app title="Keuangan" :wide="true">
    @include('accounting::partials.nav')

    <div class="flex flex-wrap items-center justify-between gap-3">
        @include('accounting::partials.period-picker', ['period' => $period, 'action' => route('finance.index')])
        @if ($canRecord)
            <div class="flex gap-2">
                <a href="{{ route('finance.transactions.create') }}" class="rounded-lg bg-brand-600 px-3 py-2 text-sm font-medium text-white hover:bg-brand-700">Catat transaksi</a>
                <a href="{{ route('finance.opening-balance.show') }}" class="rounded-lg bg-white px-3 py-2 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Saldo awal</a>
            </div>
        @endif
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ([
            ['Total pemasukan', $summary['total_income'], false],
            ['Total pengeluaran', $summary['total_expenses'], false],
            ['Arus kas bersih', $summary['net_cash_flow'], true],
            ['Tabungan periode ini', $summary['monthly_savings'], true],
            ['Total aset', $summary['total_assets'], false],
            ['Total kewajiban', $summary['total_liabilities'], false],
            ['Kekayaan bersih', $summary['net_worth'], true],
        ] as [$label, $amount, $signed])
            <x-ui.card>
                <p class="text-sm text-slate-500">{{ $label }}</p>
                <p class="mt-1 text-xl font-semibold"><x-ui.money :amount="$amount" :currency="$currency" :signed="$signed" /></p>
            </x-ui.card>
        @endforeach
        <x-ui.card>
            <p class="text-sm text-slate-500">Tingkat tabungan</p>
            <p class="mt-1 text-xl font-semibold">{{ number_format((float) $summary['savings_rate'], 1, ',', '.') }}%</p>
            <p class="text-xs text-slate-500">(Pemasukan − Pengeluaran) ÷ Pemasukan</p>
        </x-ui.card>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        @foreach ([['Distribusi pengeluaran', 'expense_distribution', 'bg-red-400'], ['Distribusi pemasukan', 'income_distribution', 'bg-emerald-500']] as [$title, $key, $color])
            <x-ui.card :title="$title">
                <ul class="space-y-2 text-sm">
                    @forelse ($summary[$key] as $item)
                        <li>
                            <div class="flex justify-between gap-2">
                                <a href="{{ route('finance.accounts.show', $item['account_id']) }}" class="hover:underline">{{ $item['code'] }} {{ $item['name'] }}</a>
                                <span class="tabular-nums"><x-ui.money :amount="$item['amount']" :currency="$currency" /> · {{ $item['percent'] }}%</span>
                            </div>
                            <div class="h-1.5 rounded bg-slate-100"><div class="h-1.5 rounded {{ $color }}" style="width: {{ min(100, (int) $item['percent']) }}%"></div></div>
                        </li>
                    @empty
                        <li class="text-slate-500">Belum ada data pada periode ini.</li>
                    @endforelse
                </ul>
            </x-ui.card>
        @endforeach
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card title="Saldo kas, bank, dan e-wallet">
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($summary['cash_balances'] as $c)
                    <li class="flex justify-between py-2"><a class="hover:underline" href="{{ route('finance.accounts.show', $c['account_id']) }}">{{ $c['code'] }} {{ $c['name'] }}</a><x-ui.money :amount="$c['balance']" :currency="$currency" :signed="true" /></li>
                @empty
                    <li class="py-2 text-slate-500">Belum ada akun kas/bank bersaldo.</li>
                @endforelse
            </ul>
        </x-ui.card>
        <x-ui.card title="Tren nilai aset" subtitle="Akhir bulan, 6 bulan terakhir">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-slate-500"><th class="py-1">Bulan</th><th class="text-right">Aset</th><th class="text-right">Kekayaan bersih</th><th class="text-right">Tabungan</th></tr></thead>
                    <tbody>
                        @foreach ($summary['trend'] as $m)
                            <tr class="border-t border-slate-100"><td class="py-1">{{ $m['month'] }}</td><td class="text-right"><x-ui.money :amount="$m['assets']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$m['net_worth']" :currency="$currency" :signed="true" /></td><td class="text-right"><x-ui.money :amount="$m['savings']" :currency="$currency" :signed="true" /></td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.card>
    </div>
</x-layouts.app>
