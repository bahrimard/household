<x-ui.card title="Keuangan bulan ini" subtitle="Ringkasan dari jurnal" class="lg:col-span-2">
    <x-slot:actions><a href="{{ route('finance.index') }}" class="text-sm text-brand-700 hover:underline">Buka keuangan</a></x-slot:actions>
    <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
        <div><dt class="text-slate-500">Pemasukan</dt><dd class="font-semibold"><x-ui.money :amount="$summary['total_income']" :currency="$currency" /></dd></div>
        <div><dt class="text-slate-500">Pengeluaran</dt><dd class="font-semibold"><x-ui.money :amount="$summary['total_expenses']" :currency="$currency" /></dd></div>
        <div><dt class="text-slate-500">Arus kas bersih</dt><dd class="font-semibold"><x-ui.money :amount="$summary['net_cash_flow']" :currency="$currency" :signed="true" /></dd></div>
        <div><dt class="text-slate-500">Kekayaan bersih</dt><dd class="font-semibold"><x-ui.money :amount="$summary['net_worth']" :currency="$currency" :signed="true" /></dd></div>
    </dl>
</x-ui.card>
