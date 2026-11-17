<x-layouts.app title="Transaksi" :wide="true">
    @include('accounting::partials.nav')

    <x-ui.card>
        <x-slot:actions>
            @if ($canRecord)
                <a href="{{ route('finance.transactions.create') }}" class="rounded-lg bg-brand-600 px-3 py-1.5 text-sm text-white hover:bg-brand-700">Catat transaksi</a>
                <a href="{{ route('finance.transactions.create', ['mode' => 'advanced']) }}" class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Formulir lanjutan</a>
            @endif
        </x-slot:actions>

        <form method="GET" class="mb-4 grid gap-2 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><label for="q" class="block text-xs text-slate-500">Cari</label><input id="q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Deskripsi / referensi" class="block w-full rounded-lg border-slate-300 text-sm"></div>
            <div><label for="from" class="block text-xs text-slate-500">Dari tanggal</label><input id="from" type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="block w-full rounded-lg border-slate-300 text-sm"></div>
            <div><label for="to" class="block text-xs text-slate-500">Sampai tanggal</label><input id="to" type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="block w-full rounded-lg border-slate-300 text-sm"></div>
            <div><label for="type" class="block text-xs text-slate-500">Tipe</label>
                <select id="type" name="type" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua</option>@foreach ($types as $t)<option value="{{ $t->value }}" @selected(($filters['type'] ?? '') === $t->value)>{{ $t->label() }}</option>@endforeach</select></div>
            <div><label for="status" class="block text-xs text-slate-500">Status</label>
                <select id="status" name="status" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua</option>@foreach (['draft' => 'Draf', 'pending' => 'Menunggu persetujuan', 'posted' => 'Diposting', 'voided' => 'Di-void'] as $v => $l)<option value="{{ $v }}" @selected(($filters['status'] ?? '') === $v)>{{ $l }}</option>@endforeach</select></div>
            <div><label for="account_id" class="block text-xs text-slate-500">Akun</label>
                <select id="account_id" name="account_id" class="block w-full rounded-lg border-slate-300 text-sm">@include('accounting::partials.account-options', ['accounts' => $accounts, 'selected' => $filters['account_id'] ?? ''])</select></div>
            <div><label for="category_id" class="block text-xs text-slate-500">Kategori</label>
                <select id="category_id" name="category_id" class="block w-full rounded-lg border-slate-300 text-sm">@include('accounting::partials.account-options', ['accounts' => $accounts, 'only' => ['income', 'expense'], 'selected' => $filters['category_id'] ?? ''])</select></div>
            <div><label for="person_id" class="block text-xs text-slate-500">Anggota</label>
                <select id="person_id" name="person_id" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua</option>@foreach ($members as $m)<option value="{{ $m->id }}" @selected(($filters['person_id'] ?? '') === $m->id)>{{ $m->fullName }}</option>@endforeach</select></div>
            <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-4"><x-ui.button>Terapkan filter</x-ui.button><a href="{{ route('finance.transactions.index') }}" class="rounded-lg px-3 py-2 text-sm text-slate-600 hover:bg-slate-100">Reset</a></div>
        </form>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th class="py-2">Tanggal</th><th>Deskripsi</th><th>Tipe</th><th>Akun</th><th class="text-right">Jumlah</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($transactions as $t)
                        <tr class="border-t border-slate-100 align-top">
                            <td class="py-2 whitespace-nowrap">{{ \App\Shared\Support\Format::date($t->occurred_on) }}</td>
                            <td><a class="font-medium text-brand-700 hover:underline" href="{{ route('finance.transactions.show', $t->id) }}">{{ $t->description }}</a>@if ($t->reference_no)<div class="text-xs text-slate-500">Ref: {{ $t->reference_no }}</div>@endif</td>
                            <td>{{ \App\Modules\Accounting\Domain\TransactionType::from($t->type)->label() }}</td>
                            <td class="text-slate-600">{{ collect([$t->from_name, $t->to_name, $t->category_name])->filter()->implode(' → ') ?: ($t->is_advanced ? 'Jurnal lanjutan' : '—') }}</td>
                            <td class="text-right"><x-ui.money :amount="$t->amount" :currency="trim($t->currency)" /></td>
                            <td><x-ui.badge :color="['posted' => 'green', 'draft' => 'slate', 'pending' => 'amber', 'voided' => 'red'][$t->status]">{{ ['posted' => 'Diposting', 'draft' => 'Draf', 'pending' => 'Menunggu', 'voided' => 'Di-void'][$t->status] }}</x-ui.badge></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-6 text-center text-slate-500">Belum ada transaksi yang cocok.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $transactions->links() }}</div>
    </x-ui.card>
</x-layouts.app>
