<x-layouts.app title="Laba rugi" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card>
        <x-slot:actions>@if ($canExport)@include('accounting::partials.export-links', ['route' => 'finance.reports.income-statement', 'query' => ['view' => 'custom', 'from' => $period->from, 'to' => $period->to], 'formats' => ['xlsx', 'csv', 'pdf']])@endif</x-slot:actions>
        <div class="mb-4">@include('accounting::partials.period-picker', ['period' => $period, 'action' => route('finance.reports.income-statement')])</div>
        <div class="grid gap-6 lg:grid-cols-2">
            <div><h2 class="mb-1 font-semibold">Pendapatan</h2>
                <table class="w-full text-sm"><tbody>@include('accounting::reports._rows', ['rows' => $is['income']])
                    <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5">Total pendapatan</td><td class="text-right"><x-ui.money :amount="$is['total_income']" :currency="$currency" /></td></tr></tbody></table></div>
            <div><h2 class="mb-1 font-semibold">Beban</h2>
                <table class="w-full text-sm"><tbody>@include('accounting::reports._rows', ['rows' => $is['expenses']])
                    <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5">Total beban</td><td class="text-right"><x-ui.money :amount="$is['total_expenses']" :currency="$currency" /></td></tr></tbody></table></div>
        </div>
        <p class="mt-4 rounded-lg bg-slate-50 p-3 text-sm">Laba/rugi bersih: <strong><x-ui.money :amount="$is['net']" :currency="$currency" :signed="true" /></strong></p>
    </x-ui.card>
</x-layouts.app>
