<x-layouts.app title="Neraca" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card :subtitle="'Per '.\App\Shared\Support\Format::date($asOf)">
        <x-slot:actions>@if ($canExport)@include('accounting::partials.export-links', ['route' => 'finance.reports.balance-sheet', 'query' => ['as_of' => $asOf], 'formats' => ['xlsx', 'csv', 'pdf']])@endif</x-slot:actions>
        <form method="GET" class="mb-4 flex items-end gap-2 text-sm"><div><label for="as_of" class="block text-xs text-slate-500">Per tanggal</label><input id="as_of" type="date" name="as_of" value="{{ $asOf }}" class="rounded-lg border-slate-300 text-sm"></div><x-ui.button variant="secondary">Terapkan</x-ui.button></form>

        <div class="grid gap-6 lg:grid-cols-2">
            <div>
                <h2 class="mb-1 font-semibold">Aset</h2>
                <table class="w-full text-sm"><tbody>@include('accounting::reports._rows', ['rows' => $bs['assets']])
                    <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5">Total aset</td><td class="text-right"><x-ui.money :amount="$bs['total_assets']" :currency="$currency" /></td></tr></tbody></table>
            </div>
            <div>
                <h2 class="mb-1 font-semibold">Kewajiban</h2>
                <table class="w-full text-sm"><tbody>@include('accounting::reports._rows', ['rows' => $bs['liabilities']])
                    <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5">Total kewajiban</td><td class="text-right"><x-ui.money :amount="$bs['total_liabilities']" :currency="$currency" /></td></tr></tbody></table>
                <h2 class="mb-1 mt-4 font-semibold">Ekuitas</h2>
                <table class="w-full text-sm"><tbody>@include('accounting::reports._rows', ['rows' => $bs['equity']])
                    <tr class="border-t border-slate-100"><td class="py-1.5">Laba berjalan (pendapatan − beban)</td><td class="text-right"><x-ui.money :amount="$bs['current_earnings']" :currency="$currency" :signed="true" /></td></tr>
                    <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5">Total ekuitas</td><td class="text-right"><x-ui.money :amount="$bs['total_equity']" :currency="$currency" :signed="true" /></td></tr></tbody></table>
            </div>
        </div>
        <div class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-slate-50 p-3 text-sm">
            <span>Kekayaan bersih (aset − kewajiban): <strong><x-ui.money :amount="$bs['net_worth']" :currency="$currency" :signed="true" /></strong></span>
            <x-ui.badge :color="$bs['balanced'] ? 'green' : 'red'">{{ $bs['balanced'] ? 'Aset = Kewajiban + Ekuitas' : 'Tidak seimbang' }}</x-ui.badge>
        </div>
    </x-ui.card>
</x-layouts.app>
