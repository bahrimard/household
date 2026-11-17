<x-layouts.app title="Rekonsiliasi kas &amp; bank" :wide="true">
    @include('accounting::partials.nav')
    @if ($canReconcile)
        <x-ui.card title="Mulai rekonsiliasi">
            <form method="POST" action="{{ route('finance.reconciliations.store') }}" class="grid gap-3 sm:grid-cols-4">
                @csrf
                <div class="space-y-1"><label for="account_id" class="field-label">Akun kas/bank</label>
                    <select id="account_id" name="account_id" required class="block w-full rounded-lg border-slate-300 text-sm"><option value="">— pilih —</option>@foreach ($cashAccounts as $a)<option value="{{ $a->id }}">{{ $a->code }} {{ $a->name }}</option>@endforeach</select></div>
                <x-ui.input name="statement_date" type="date" label="Tanggal rekening koran" required />
                <x-ui.input name="statement_balance" label="Saldo rekening koran" inputmode="decimal" required />
                <div class="flex items-end"><x-ui.button>Mulai</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif
    <x-ui.card title="Riwayat">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Tanggal</th><th scope="col">Akun</th><th scope="col" class="text-right">Saldo rekening koran</th><th scope="col">Status</th></tr></thead>
            <tbody>
                @forelse ($reconciliations as $r)
                    <tr class="border-t border-slate-100"><td class="py-2"><a class="text-brand-700 hover:underline" href="{{ route('finance.reconciliations.show', $r->id) }}">{{ \App\Shared\Support\Format::date($r->statement_date) }}</a></td><td>{{ $accountNames[$r->account_id] ?? '—' }}</td><td class="text-right"><x-ui.money :amount="$r->statement_balance" :currency="$currency" :signed="true" /></td><td><x-ui.badge :color="$r->status === 'completed' ? 'green' : 'amber'">{{ $r->status === 'completed' ? 'Selesai' : 'Berjalan' }}</x-ui.badge></td></tr>
                @empty
                    <tr><td colspan="4" class="py-6 text-center text-slate-500">Belum ada rekonsiliasi.</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-ui.card>
</x-layouts.app>
