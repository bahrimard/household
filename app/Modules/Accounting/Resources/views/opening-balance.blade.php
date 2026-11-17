<x-layouts.app title="Saldo awal" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card subtitle="Isi saldo awal akun aset dan kewajiban. Selisih bersih dicatat ke Ekuitas 3100 Saldo Awal dalam satu jurnal seimbang.">
        <form method="POST" action="{{ route('finance.opening-balance.store') }}" class="space-y-4">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <div class="max-w-xs"><x-ui.input name="date" type="date" label="Tanggal saldo awal" :value="now()->startOfMonth()->format('Y-m-d')" required /></div>
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach ($accounts as $a)
                    <div class="space-y-1"><label for="bal-{{ $a->id }}" class="block text-sm font-medium text-slate-700">{{ $a->code }} {{ $a->name }} <span class="text-xs text-slate-500">({{ $a->type === 'asset' ? 'aset' : 'kewajiban' }})</span></label>
                        <input id="bal-{{ $a->id }}" name="balances[{{ $a->id }}]" inputmode="decimal" placeholder="0" class="block w-full rounded-lg border-slate-300 text-sm"></div>
                @endforeach
            </div>
            <x-ui.button>Catat saldo awal</x-ui.button>
        </form>
    </x-ui.card>
</x-layouts.app>
