<x-layouts.app :title="'Rekonsiliasi '.($account->name ?? '')" :wide="true">
    @include('accounting::partials.nav')
    <div class="grid gap-3 sm:grid-cols-4">
        <x-ui.card><p class="text-sm text-slate-500">Saldo rekening koran</p><p class="text-lg font-semibold"><x-ui.money :amount="$summary['statement_balance']" :currency="$currency" :signed="true" /></p></x-ui.card>
        <x-ui.card><p class="text-sm text-slate-500">Saldo ter-clear</p><p class="text-lg font-semibold"><x-ui.money :amount="$summary['cleared_balance']" :currency="$currency" :signed="true" /></p></x-ui.card>
        <x-ui.card><p class="text-sm text-slate-500">Selisih</p><p class="text-lg font-semibold {{ bccomp($summary['difference'], '0', 4) === 0 ? 'text-emerald-700' : 'text-red-700' }}"><x-ui.money :amount="$summary['difference']" :currency="$currency" :signed="true" /></p></x-ui.card>
        <x-ui.card><p class="text-sm text-slate-500">Saldo buku</p><p class="text-lg font-semibold"><x-ui.money :amount="$summary['book_balance']" :currency="$currency" :signed="true" /></p></x-ui.card>
    </div>

    <x-ui.card title="Item jurnal" subtitle="Centang item yang sudah muncul di rekening koran (status 'cleared' disimpan terpisah; jurnal tidak diubah).">
        <x-slot:actions>
            @if ($rec->status === 'open' && $canReconcile)
                <form method="POST" action="{{ route('finance.reconciliations.complete', $rec->id) }}">@csrf<x-ui.button>Selesaikan</x-ui.button></form>
                <form method="POST" action="{{ route('finance.reconciliations.cancel', $rec->id) }}" onsubmit="return confirm('Batalkan rekonsiliasi ini?')">@csrf @method('DELETE')<x-ui.button variant="secondary">Batalkan</x-ui.button></form>
            @endif
        </x-slot:actions>
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Cleared</th><th scope="col">Tanggal</th><th scope="col">Deskripsi</th><th scope="col" class="text-right">Debit</th><th scope="col" class="text-right">Kredit</th></tr></thead>
            <tbody>
                @foreach ($candidates as $c)
                    <tr class="border-t border-slate-100">
                        <td class="py-1.5">
                            @if ($rec->status === 'open' && $canReconcile)
                                <form method="POST" action="{{ route('finance.reconciliations.toggle', $rec->id) }}">@csrf
                                    <input type="hidden" name="journal_line_id" value="{{ $c['line_id'] }}"><input type="hidden" name="cleared" value="{{ $c['cleared'] ? 0 : 1 }}">
                                    <button class="rounded border px-2 py-0.5 text-xs {{ $c['cleared'] ? 'bg-emerald-100 text-emerald-800' : 'bg-white' }}" aria-label="{{ $c['cleared'] ? 'Batalkan clear' : 'Tandai cleared' }}">{{ $c['cleared'] ? '✓ cleared' : 'tandai' }}</button></form>
                            @else
                                {{ $c['cleared'] ? '✓' : '' }}
                            @endif
                        </td>
                        <td>{{ \App\Shared\Support\Format::date($c['date']) }}</td>
                        <td><a class="text-brand-700 hover:underline" href="{{ route('finance.transactions.show', $c['transaction_id']) }}">{{ $c['description'] }}</a></td>
                        <td class="text-right"><x-ui.money :amount="$c['debit']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$c['credit']" :currency="$currency" /></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-ui.card>
</x-layouts.app>
