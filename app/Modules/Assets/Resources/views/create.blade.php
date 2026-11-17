<x-layouts.app title="Tambah aset" :wide="true">
    @include('assets::partials.nav')

    <div class="flex gap-2 text-sm" role="tablist">
        <a href="{{ route('assets.create') }}" @class(['rounded-lg px-3 py-1.5', 'bg-brand-600 text-white' => $mode === 'new', 'bg-white ring-1 ring-slate-300' => $mode !== 'new'])>Akuisisi baru</a>
        <a href="{{ route('assets.create', ['mode' => 'register']) }}" @class(['rounded-lg px-3 py-1.5', 'bg-brand-600 text-white' => $mode === 'register', 'bg-white ring-1 ring-slate-300' => $mode !== 'register'])>Daftarkan dari transaksi</a>
    </div>

    @if ($mode === 'new')
        <x-ui.card title="Akuisisi aset baru" subtitle="Membuat aset, jurnal perolehan (Dr akun aset / Cr akun pembayaran), dan jadwal penyusutan sekaligus.">
            <form method="POST" action="{{ route('assets.store') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="grid gap-3 sm:grid-cols-3">
                    <x-ui.input name="acquisition_date" type="date" label="Tanggal perolehan" :value="($householdToday ?? now()->format('Y-m-d'))" required />
                    <x-ui.input name="acquisition_cost" label="Biaya perolehan" inputmode="decimal" required />
                    <div class="space-y-1">
                        <label for="payment_account_id" class="block text-sm font-medium text-slate-700">Dibayar dari</label>
                        <select id="payment_account_id" name="payment_account_id" required class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
                            <option value="">Pilih akun</option>
                            @foreach ($paymentAccounts as $a)<option value="{{ $a->id }}" @selected(old('payment_account_id') === $a->id)>{{ $a->code }} {{ $a->name }}</option>@endforeach
                        </select>
                        @error('payment_account_id')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div class="space-y-1 sm:col-span-3">
                        <label for="asset_account_id" class="block text-sm font-medium text-slate-700">Akun aset (opsional)</label>
                        <select id="asset_account_id" name="asset_account_id" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm sm:w-96">
                            <option value="">Bawaan kategori</option>
                            @foreach ($assetAccounts as $a)<option value="{{ $a->id }}" @selected(old('asset_account_id') === $a->id)>{{ $a->code }} {{ $a->name }}</option>@endforeach
                        </select>
                    </div>
                </div>
                @include('assets::partials.asset-fields', ['prefix' => ''])
                <x-ui.button>Simpan aset</x-ui.button>
            </form>
        </x-ui.card>
    @else
        <x-ui.card title="Daftarkan sebagai aset" subtitle="Untuk transaksi Pembelian ke akun aset yang sudah diposting. Tidak membuat jurnal baru (tidak ada jurnal ganda); hanya menautkan transaksi dan membuat jadwal penyusutan.">
            <form method="POST" action="{{ route('assets.register') }}" class="space-y-4">
                @csrf
                <div class="space-y-1">
                    <label for="transaction_id" class="block text-sm font-medium text-slate-700">ID transaksi pembelian</label>
                    @if (! empty($unlinkedPurchases))
                        <select id="transaction_id" name="transaction_id" required class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
                            <option value="">Pilih transaksi pembelian…</option>
                            @foreach ($unlinkedPurchases as $p)
                                <option value="{{ $p->id }}" @selected(old('transaction_id', $transactionId) === $p->id)>{{ \App\Shared\Support\Format::date($p->date) }} · {{ $p->description }} · {{ \App\Shared\Support\Format::money($p->amount, trim($p->currency)) }}</option>
                            @endforeach
                        </select>
                    @else
                        <input id="transaction_id" name="transaction_id" value="{{ old('transaction_id', $transactionId) }}" required placeholder="UUID transaksi (lihat halaman detail transaksi)" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
                    @endif
                    @error('transaction_id')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    @if ($transaction)
                        <p class="text-sm text-slate-600">{{ $transaction->description }} · {{ \App\Shared\Support\Format::date($transaction->date) }} · <x-ui.money :amount="$transaction->amount" :currency="trim($transaction->currency)" /> · status {{ $transaction->status }}@if ($transaction->assetId) · <span class="text-red-600">sudah terdaftar sebagai aset</span>@endif</p>
                    @elseif ($transactionId !== '')
                        <p class="text-sm text-red-600">Transaksi tidak ditemukan pada rumah tangga ini.</p>
                    @endif
                </div>
                @include('assets::partials.asset-fields', ['prefix' => ''])
                <x-ui.button>Daftarkan sebagai aset</x-ui.button>
            </form>
        </x-ui.card>
    @endif
</x-layouts.app>
