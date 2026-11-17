@php
    $parents = collect($rows)->mapWithKeys(fn ($r) => [$r['id'] => $r['parent_id']])->all();
    $typeLabels = ['asset' => 'Aset', 'liability' => 'Kewajiban', 'equity' => 'Ekuitas', 'income' => 'Pendapatan', 'expense' => 'Beban'];
@endphp
<x-layouts.app title="Bagan akun" :wide="true">
    @include('accounting::partials.nav')

    <div x-data="coaTree(@js($parents), @js(collect($rows)->map(fn ($r) => ['id' => $r['id'], 'label' => $r['code'].' '.$r['name'], 'type' => $r['type']])->values()->all()))" class="space-y-4">
        <x-ui.card>
            <x-slot:actions>
                @if ($canExport)
                    <a href="{{ route('finance.accounts.export', ['format' => 'xlsx']) }}" class="btn btn-secondary">Ekspor XLSX</a>
                    <a href="{{ route('finance.accounts.export', ['format' => 'csv']) }}" class="btn btn-secondary">Ekspor CSV</a>
                @endif
            </x-slot:actions>
            <div class="mb-3 flex flex-wrap items-end gap-3 text-sm">
                <div><label for="coa-search" class="field-label">Cari akun</label><input id="coa-search" type="search" x-model="q" placeholder="Kode atau nama" class="rounded-lg border-slate-300 text-sm"></div>
                <form method="GET" class="flex items-end gap-2"><div><label for="as_of" class="field-label">Saldo per tanggal</label><input id="as_of" type="date" name="as_of" value="{{ $asOf }}" class="rounded-lg border-slate-300 text-sm"></div><x-ui.button variant="secondary">Terapkan</x-ui.button></form>
                <button type="button" class="btn btn-ghost" @click="expandAll()">Buka semua</button>
                <button type="button" class="btn btn-ghost" @click="collapseAll()">Tutup semua</button>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Akun</th><th scope="col">Tipe</th><th scope="col" class="text-right">Saldo sendiri</th><th scope="col" class="text-right">Total (dengan sub-akun)</th>@if ($canManage)<th scope="col"></th>@endif</tr></thead>
                    <tbody>
                        @foreach ($rows as $r)
                            <tr class="border-t border-slate-100" x-show="visible('{{ $r['id'] }}', @js($r['code'].' '.$r['name']))" data-account="{{ $r['code'] }}">
                                <td class="py-1.5" style="padding-left: {{ $r['depth'] * 1.25 }}rem">
                                    @if ($r['has_children'])
                                        <button type="button" class="mr-1 inline-block w-4 text-slate-500" @click="toggle('{{ $r['id'] }}')" :aria-expanded="! collapsed['{{ $r['id'] }}']" aria-label="Buka/tutup {{ $r['name'] }}"><span x-text="collapsed['{{ $r['id'] }}'] ? '▸' : '▾'"></span></button>
                                    @else
                                        <span class="mr-1 inline-block w-4"></span>
                                    @endif
                                    <a class="hover:underline {{ $r['has_children'] ? 'font-semibold' : '' }} {{ $r['is_active'] ? '' : 'text-slate-600 line-through' }}" href="{{ route('finance.accounts.show', $r['id']) }}">{{ $r['code'] }} {{ $r['name'] }}</a>
                                    @if ($r['is_cash'])<x-ui.badge color="blue">kas</x-ui.badge>@endif
                                    @if ($r['is_contra'])<x-ui.badge color="amber">kontra</x-ui.badge>@endif
                                    @if (! $r['is_postable'])<x-ui.badge>grup</x-ui.badge>@endif
                                </td>
                                <td class="text-slate-600">{{ $typeLabels[$r['type']] }}</td>
                                <td class="text-right">@if ($r['is_postable'] || $r['has_children'])<x-ui.money :amount="$r['own']" :currency="$currency" :signed="true" />@endif</td>
                                <td class="text-right"><x-ui.money :amount="$r['total']" :currency="$currency" :signed="true" /></td>
                                @if ($canManage)
                                    <td class="whitespace-nowrap text-right"><button type="button" class="icon-btn" aria-label="Ubah akun {{ $r['code'] }} {{ $r['name'] }}" title="Ubah akun" @click="openEdit(@js(['id' => $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'], 'parent' => $r['parent_id'], 'active' => (bool) $r['is_active'], 'action' => route('finance.accounts.update', $r['id']), 'toggle' => route('finance.accounts.toggle', $r['id'])]))"><x-ui.icon name="pencil" /></button></td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.card>

        @if ($canManage)
            <div class="grid gap-4 lg:grid-cols-2">
                <x-ui.card title="Tambah akun">
                    <form method="POST" action="{{ route('finance.accounts.store') }}" class="grid gap-3 sm:grid-cols-2">
                        @csrf
                        <x-ui.input name="code" label="Kode" maxlength="20" required />
                        <x-ui.input name="name" label="Nama" maxlength="150" required />
                        <x-ui.select name="type" label="Tipe" :options="collect($types)->mapWithKeys(fn ($t) => [$t->value => $t->label()])->all()" />
                        <div class="space-y-1"><label for="parent_id" class="field-label">Induk</label>
                            <select id="parent_id" name="parent_id" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">— tingkat atas —</option>@foreach ($rows as $p)<option value="{{ $p['id'] }}">{{ $p['code'] }} {{ $p['name'] }} ({{ $typeLabels[$p['type']] }})</option>@endforeach</select></div>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_postable" value="1" checked> Dapat diposting</label>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_cash" value="1"> Akun kas/bank/e-wallet</label>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_contra" value="1"> Akun kontra</label>
                        <div class="sm:col-span-2"><x-ui.button>Tambah akun</x-ui.button></div>
                    </form>
                </x-ui.card>
                <x-ui.card title="Impor bagan akun" subtitle="Kolom: Kode, Nama, Tipe, Kode Induk, Dapat Diposting, Kas/Bank, Kontra">
                    <form method="POST" action="{{ route('finance.accounts.import') }}" enctype="multipart/form-data" class="space-y-3">
                        @csrf
                        <div><label for="coa-file" class="field-label">Berkas XLSX/CSV</label><input id="coa-file" type="file" name="file" accept=".xlsx,.csv" required class="text-sm"></div>
                        <x-ui.button variant="secondary">Impor</x-ui.button>
                    </form>
                </x-ui.card>
            </div>
        @endif
        @if ($canManage)
            <x-ui.dialog id="dlg-account-edit" title="Ubah akun" class="ui-dialog-wide">
                <p class="-mt-1 mb-4 text-sm text-zinc-600" x-text="edit.code + ' · ' + typeLabels[edit.type]"></p>
                <form method="POST" :action="edit.action" class="form-grid">
                    @csrf @method('PUT')
                    <div><label class="field-label" for="acc-name">Nama</label><input id="acc-name" name="name" x-model="edit.name" maxlength="150"></div>
                    <div><label class="field-label" for="acc-desc">Deskripsi</label><input id="acc-desc" name="description" maxlength="1000"></div>
                    <div><label class="field-label" for="acc-sort">Urutan</label><input id="acc-sort" type="number" min="0" name="sort_order"></div>
                    <div><label class="field-label" for="acc-parent">Induk</label>
                        <select id="acc-parent" name="parent_id" x-model="edit.parent">
                            <option value="">— tingkat atas —</option>
                            <template x-for="p in parentOptions" :key="p.id"><option :value="p.id" x-text="p.label" :selected="p.id === edit.parent"></option></template>
                        </select></div>
                    <div class="ui-dialog__foot span-all">
                        <button type="submit" formmethod="dialog" formnovalidate class="btn btn-secondary">Batal</button>
                        <button type="submit" form="acc-toggle" class="btn btn-secondary" x-text="edit.active ? 'Nonaktifkan' : 'Aktifkan'"></button>
                        <x-ui.button><x-ui.icon name="check" size="h-4 w-4" /> Simpan</x-ui.button>
                    </div>
                </form>
            </x-ui.dialog>
            <form id="acc-toggle" method="POST" :action="edit.toggle" data-confirm="Akun yang dinonaktifkan tidak bisa dipakai di transaksi baru. Riwayatnya tetap tersimpan.">@csrf<input type="hidden" name="active" :value="edit.active ? 0 : 1"></form>
        @endif
    </div>

    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('coaTree', (parents, accounts) => ({
                q: '', collapsed: {}, parents, accounts,
                typeLabels: @js($typeLabels),
                edit: { id: null, code: '', name: '', type: 'asset', parent: '', active: true, action: '', toggle: '' },
                get parentOptions() { return this.accounts.filter((a) => a.type === this.edit.type && a.id !== this.edit.id); },
                openEdit(row) {
                    this.edit = { ...row, parent: row.parent || '' };
                    this.$nextTick(() => document.getElementById('dlg-account-edit').showModal());
                },
                toggle(id) { this.collapsed[id] = !this.collapsed[id]; },
                expandAll() { this.collapsed = {}; },
                collapseAll() { Object.values(this.parents).filter(Boolean).forEach((id) => { this.collapsed[id] = true; }); },
                visible(id, label) {
                    if (this.q.trim() !== '') return label.toLowerCase().includes(this.q.trim().toLowerCase());
                    let p = this.parents[id];
                    while (p) { if (this.collapsed[p]) return false; p = this.parents[p]; }
                    return true;
                },
            }));
        });
    </script>
</x-layouts.app>
