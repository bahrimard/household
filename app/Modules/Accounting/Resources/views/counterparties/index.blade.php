<x-layouts.app title="Lawan transaksi" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card subtitle="Penjual, pembeli, atau penerima yang dapat dipilih pada transaksi.">
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($counterparties as $c)
                <li class="flex items-center justify-between gap-2 py-2">
                    <span><span class="font-medium {{ $c->is_active ? '' : 'text-slate-400 line-through' }}">{{ $c->name }}</span> <x-ui.badge>{{ $types[$c->type] ?? $c->type }}</x-ui.badge></span>
                    @if ($canManage)<form method="POST" action="{{ route('finance.counterparties.toggle', $c->id) }}">@csrf<input type="hidden" name="active" value="{{ $c->is_active ? 0 : 1 }}"><button class="text-brand-700 hover:underline">{{ $c->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button></form>@endif
                </li>
            @empty
                <li class="py-4 text-slate-500">Belum ada lawan transaksi.</li>
            @endforelse
        </ul>
    </x-ui.card>
    @if ($canManage)
        <x-ui.card title="Tambah lawan transaksi">
            <form method="POST" action="{{ route('finance.counterparties.store') }}" class="grid gap-3 sm:grid-cols-4">
                @csrf
                <x-ui.input name="name" label="Nama" maxlength="150" required />
                <x-ui.select name="type" label="Jenis" :options="$types" />
                <x-ui.input name="phone" label="Telepon" maxlength="40" />
                <div class="flex items-end"><x-ui.button>Tambah</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif
</x-layouts.app>
