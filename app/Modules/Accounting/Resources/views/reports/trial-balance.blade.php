<x-layouts.app title="Neraca saldo" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card :subtitle="'Per '.\App\Shared\Support\Format::date($asOf)">
        <form method="GET" class="mb-4 flex items-end gap-2 text-sm"><div><label for="as_of" class="field-label">Per tanggal</label><input id="as_of" type="date" name="as_of" value="{{ $asOf }}" class="rounded-lg border-slate-300 text-sm"></div><x-ui.button variant="secondary">Terapkan</x-ui.button></form>
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Akun</th><th scope="col" class="text-right">Debit</th><th scope="col" class="text-right">Kredit</th></tr></thead>
            <tbody>
                @foreach ($tb['rows'] as $r)
                    <tr class="border-t border-slate-100"><td class="py-1.5"><a class="hover:underline" href="{{ route('finance.accounts.show', $r['account_id']) }}">{{ $r['code'] }} {{ $r['name'] }}</a></td><td class="text-right"><x-ui.money :amount="$r['debit']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$r['credit']" :currency="$currency" /></td></tr>
                @endforeach
                <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5">Total <x-ui.badge :color="$tb['balanced'] ? 'green' : 'red'">{{ $tb['balanced'] ? 'seimbang' : 'tidak seimbang' }}</x-ui.badge></td><td class="text-right"><x-ui.money :amount="$tb['total_debit']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$tb['total_credit']" :currency="$currency" /></td></tr>
            </tbody>
        </table>
    </x-ui.card>
</x-layouts.app>
