@php
    $t = $transaction;
    $action = $t ? route('finance.transactions.update', $t->id) : route('finance.transactions.store');
    $initialLines = old('lines', $lines ?: [['account_id' => '', 'debit' => '', 'credit' => '', 'memo' => '', 'person_id' => ''], ['account_id' => '', 'debit' => '', 'credit' => '', 'memo' => '', 'person_id' => '']]);
    $val = fn (string $k, $default = '') => old($k, $t?->{$k} ?? $default);
    $paymentLabels = ['cash' => 'Tunai', 'bank_transfer' => 'Transfer bank', 'e_wallet' => 'E-wallet', 'card' => 'Kartu', 'qris' => 'QRIS', 'other' => 'Lainnya'];
@endphp
<x-layouts.app :title="$t ? 'Ubah draf transaksi' : 'Catat transaksi'" :wide="true">
    @include('accounting::partials.nav')

    <div x-data="txForm(@js(['mode' => old('mode', $mode), 'type' => old('type', $prefillType), 'lines' => array_values($initialLines), 'householdId' => $householdId, 'editing' => (bool) $t]))">
        <div class="mb-3 flex gap-2 text-sm" role="tablist" aria-label="Mode formulir">
            <button type="button" role="tab" :aria-selected="mode === 'simple'" @click="mode = 'simple'" :class="mode === 'simple' ? 'bg-brand-600 text-white' : 'bg-white ring-1 ring-slate-300'" class="rounded-lg px-3 py-1.5">Formulir sederhana</button>
            <button type="button" role="tab" :aria-selected="mode === 'advanced'" @click="mode = 'advanced'" :class="mode === 'advanced' ? 'bg-brand-600 text-white' : 'bg-white ring-1 ring-slate-300'" class="rounded-lg px-3 py-1.5">Formulir lanjutan (jurnal)</button>
        </div>

        <form method="POST" action="{{ $action }}" @submit="submitForm($event)" x-ref="form" class="space-y-4">
            @csrf
            @if ($t) @method('PUT') @endif
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

            <x-ui.card :title="$t ? 'Ubah draf' : 'Transaksi baru'">
                <p x-show="offlineQueued" x-cloak class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200" role="status">Anda sedang offline. Transaksi disimpan di perangkat dan akan dikirim otomatis saat online (tidak akan terkirim ganda).</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="space-y-1">
                        <label for="type" class="block text-sm font-medium text-slate-700">Tipe</label>
                        <select id="type" name="type" x-model="type" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
                            @foreach ($types as $tp)
                                <option value="{{ $tp->value }}" @if (! $tp->hasSimpleRule()) :disabled="mode !== 'advanced'" @endif @selected(old('type', $prefillType) === $tp->value)>{{ $tp->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-ui.input name="occurred_on" type="date" label="Tanggal" :value="$val('occurred_on', ($householdToday ?? now()->format('Y-m-d')))" required />
                    <div class="sm:col-span-2"><x-ui.input name="description" label="Deskripsi" :value="$val('description')" maxlength="500" required /></div>

                    {{-- Mode sederhana --}}
                    <template x-if="mode === 'simple'">
                        <div class="grid gap-3 sm:col-span-2 sm:grid-cols-2">
                            <div class="space-y-1"><label for="amount" class="block text-sm font-medium text-slate-700">Jumlah</label>
                                <input id="amount" name="amount" inputmode="decimal" value="{{ old('amount', $t && ! $t->is_advanced ? rtrim(rtrim((string) $t->amount, '0'), '.') : '') }}" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm" placeholder="mis. 150000" required></div>
                            <div class="space-y-1" x-show="needsFrom">
                                <label for="from_account_id" class="block text-sm font-medium text-slate-700" x-text="labels.from">Dari akun</label>
                                <select id="from_account_id" name="from_account_id" :disabled="! needsFrom" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">@include('accounting::partials.account-options', ['accounts' => $accounts, 'only' => ['asset', 'liability'], 'selected' => $val('from_account_id')])</select>
                            </div>
                            <div class="space-y-1" x-show="needsTo">
                                <label for="to_account_id" class="block text-sm font-medium text-slate-700" x-text="labels.to">Ke akun</label>
                                <select id="to_account_id" name="to_account_id" :disabled="! needsTo" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">@include('accounting::partials.account-options', ['accounts' => $accounts, 'only' => ['asset', 'liability'], 'selected' => $val('to_account_id')])</select>
                            </div>
                            <div class="space-y-1" x-show="needsCategory">
                                <label for="category_account_id" class="block text-sm font-medium text-slate-700">Kategori</label>
                                <select id="category_account_id" name="category_account_id" :disabled="! needsCategory" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">@include('accounting::partials.account-options', ['accounts' => $accounts, 'only' => ['income', 'expense'], 'selected' => $val('category_account_id')])</select>
                            </div>
                        </div>
                    </template>

                    <div class="space-y-1">
                        <label for="person_id" class="block text-sm font-medium text-slate-700">Anggota (alokasi)</label>
                        <select id="person_id" name="person_id" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm"><option value="">— tidak ada —</option>@foreach ($members as $m)<option value="{{ $m->id }}" @selected($val('person_id') === $m->id)>{{ $m->fullName }}</option>@endforeach</select>
                    </div>
                    <div class="space-y-1">
                        <label for="counterparty_id" class="block text-sm font-medium text-slate-700">Lawan transaksi</label>
                        <select id="counterparty_id" name="counterparty_id" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm"><option value="">— tidak ada —</option>@foreach ($counterparties as $c)<option value="{{ $c->id }}" @selected($val('counterparty_id') === $c->id)>{{ $c->name }}</option>@endforeach</select>
                    </div>
                    <div class="space-y-1">
                        <label for="payment_method" class="block text-sm font-medium text-slate-700">Metode pembayaran</label>
                        <select id="payment_method" name="payment_method" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm"><option value="">— tidak ada —</option>@foreach ($paymentMethods as $pm)<option value="{{ $pm }}" @selected($val('payment_method') === $pm)>{{ $paymentLabels[$pm] ?? $pm }}</option>@endforeach</select>
                    </div>
                    <x-ui.input name="reference_no" label="Nomor referensi" :value="$val('reference_no')" maxlength="100" />
                    <div class="sm:col-span-2"><x-ui.textarea name="notes" label="Catatan" :value="$val('notes')" rows="2" /></div>
                </div>
            </x-ui.card>

            {{-- Mode lanjutan: baris jurnal eksplisit --}}
            <template x-if="mode === 'advanced'">
                <x-ui.card title="Baris jurnal" subtitle="Total debit harus sama dengan total kredit">
                    <div class="space-y-2">
                        <template x-for="(line, i) in lines" :key="i">
                            <div class="grid gap-2 rounded-lg border border-slate-200 p-2 sm:grid-cols-12">
                                <div class="sm:col-span-4"><label class="sr-only" :for="'line-account-' + i">Akun</label>
                                    <select :id="'line-account-' + i" :name="'lines[' + i + '][account_id]'" x-model="line.account_id" class="block w-full rounded-lg border-slate-300 text-sm">@include('accounting::partials.account-options', ['accounts' => $accounts])</select></div>
                                <div class="sm:col-span-2"><label class="sr-only" :for="'line-debit-' + i">Debit</label><input :id="'line-debit-' + i" :name="'lines[' + i + '][debit]'" x-model="line.debit" inputmode="decimal" placeholder="Debit" class="block w-full rounded-lg border-slate-300 text-sm"></div>
                                <div class="sm:col-span-2"><label class="sr-only" :for="'line-credit-' + i">Kredit</label><input :id="'line-credit-' + i" :name="'lines[' + i + '][credit]'" x-model="line.credit" inputmode="decimal" placeholder="Kredit" class="block w-full rounded-lg border-slate-300 text-sm"></div>
                                <div class="sm:col-span-2"><label class="sr-only" :for="'line-person-' + i">Anggota</label>
                                    <select :id="'line-person-' + i" :name="'lines[' + i + '][person_id]'" x-model="line.person_id" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">Anggota</option>@foreach ($members as $m)<option value="{{ $m->id }}">{{ $m->fullName }}</option>@endforeach</select></div>
                                <div class="flex items-center gap-1 sm:col-span-2"><label class="sr-only" :for="'line-memo-' + i">Memo</label><input :id="'line-memo-' + i" :name="'lines[' + i + '][memo]'" x-model="line.memo" placeholder="Memo" class="block w-full rounded-lg border-slate-300 text-sm">
                                    <button type="button" class="rounded p-1 text-slate-500 hover:bg-slate-100" @click="lines.splice(i, 1)" x-show="lines.length > 2" aria-label="Hapus baris">✕</button></div>
                            </div>
                        </template>
                    </div>
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-sm">
                        <button type="button" class="rounded-lg bg-white px-3 py-1.5 ring-1 ring-slate-300 hover:bg-slate-50" @click="lines.push({account_id: '', debit: '', credit: '', memo: '', person_id: ''})">+ Tambah baris</button>
                        <p :class="balanced ? 'text-emerald-700' : 'text-red-600'" role="status">Debit <span x-text="fmt(totalDebit)"></span> · Kredit <span x-text="fmt(totalCredit)"></span> <span x-text="balanced ? '(seimbang)' : '(belum seimbang)'"></span></p>
                    </div>
                </x-ui.card>
            </template>

            <div class="flex flex-wrap gap-2">
                <x-ui.button name="post" value="0">Simpan sebagai draf</x-ui.button>
                @if ($canPost && ! $t)
                    <button type="submit" name="post" value="1" class="inline-flex items-center rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-emerald-700">Simpan &amp; posting</button>
                @endif
                <a href="{{ route('finance.transactions.index') }}" class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100">Batal</a>
            </div>
        </form>
    </div>

    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('txForm', (init) => ({
                mode: init.mode, type: init.type, lines: init.lines, offlineQueued: false,
                get needsFrom() { return ['expense', 'transfer', 'purchase', 'loan', 'debt_repayment'].includes(this.type); },
                get needsTo() { return ['income', 'transfer', 'purchase', 'sale', 'loan', 'debt_repayment', 'receivable', 'payable'].includes(this.type); },
                get needsCategory() { return ['income', 'expense', 'sale', 'receivable', 'payable'].includes(this.type); },
                get labels() {
                    return { from: this.type === 'loan' ? 'Sumber pinjaman (kewajiban)' : 'Dari akun', to: this.type === 'payable' ? 'Akun utang' : (this.type === 'purchase' ? 'Aset yang dibeli' : 'Ke akun') };
                },
                // Hanya tampilan: server yang menghitung dan memvalidasi secara presisi.
                get totalDebit() { return this.lines.reduce((s, l) => s + (parseFloat(l.debit) || 0), 0); },
                get totalCredit() { return this.lines.reduce((s, l) => s + (parseFloat(l.credit) || 0), 0); },
                get balanced() { return Math.abs(this.totalDebit - this.totalCredit) < 0.00005 && this.totalDebit > 0; },
                fmt(n) { return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 4 }).format(n); },
                submitForm(event) {
                    if (navigator.onLine || this.mode !== 'simple' || init.editing || !window.hhOffline) return;
                    // Offline: simpan draf di perangkat; sinkron otomatis saat online dengan Idempotency-Key.
                    event.preventDefault();
                    const data = {};
                    new FormData(this.$refs.form).forEach((v, k) => { if (k !== '_token' && k !== '_method') data[k] = v; });
                    if (event.submitter && event.submitter.name === 'post') data.post = event.submitter.value;
                    window.hhOffline.queue(this.$refs.form.action, data, init.householdId);
                    this.offlineQueued = true;
                },
            }));
        });
    </script>
</x-layouts.app>
