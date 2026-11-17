@php
    $parents = collect($rows)->mapWithKeys(fn ($r) => [$r['id'] => $r['parent_id']])->all();
    $typeLabels = ['asset' => 'Aset', 'liability' => 'Kewajiban', 'equity' => 'Ekuitas', 'income' => 'Pendapatan', 'expense' => 'Beban'];
@endphp
<x-layouts.app title="Bagan akun" :wide="true">
    @include('accounting::partials.nav')

    <div x-data="coaTree(@js($parents))" class="space-y-4">
        <x-ui.card>
            <x-slot:actions>
                @if ($canExport)
                    <a href="{{ route('finance.accounts.export', ['format' => 'xlsx']) }}" class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Ekspor XLSX</a>
                    <a href="{{ route('finance.accounts.export', ['format' => 'csv']) }}" class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Ekspor CSV</a>
                @endif
            </x-slot:actions>
            <div class="mb-3 flex flex-wrap items-end gap-3 text-sm">
                <div><label for="coa-search" class="block text-xs text-slate-500">Cari akun</label><input id="coa-search" type="search" x-model="q" placeholder="Kode atau nama" class="rounded-lg border-slate-300 text-sm"></div>
                <form method="GET" class="flex items-end gap-2"><div><label for="as_of" class="block text-xs text-slate-500">Saldo per tanggal</label><input id="as_of" type="date" name="as_of" value="{{ $asOf }}" class="rounded-lg border-slate-300 text-sm"></div><x-ui.button variant="secondary">Terapkan</x-ui.button></form>
                <button type="button" class="rounded-lg px-3 py-2 text-slate-600 hover:bg-slate-100" @click="expandAll()">Buka semua</button>
                <button type="button" class="rounded-lg px-3 py-2 text-slate-600 hover:bg-slate-100" @click="collapseAll()">Tutup semua</button>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-slate-500"><th class="py-2">Akun</th><th>Tipe</th><th class="text-right">Saldo sendiri</th><th class="text-right">Total (dengan sub-akun)</th>@if ($canManage)<th></th>@endif</tr></thead>
                    <tbody>
                        @foreach ($rows as $r)
                            <tr class="border-t border-slate-100" x-show="visible('{{ $r['id'] }}', @js($r['code'].' '.$r['name']))" data-account="{{ $r['code'] }}">
                                <td class="py-1.5" style="padding-left: {{ $r['depth'] * 1.25 }}rem">
                                    @if ($r['has_children'])
                                        <button type="button" class="mr-1 inline-block w-4 text-slate-500" @click="toggle('{{ $r['id'] }}')" :aria-expanded="! collapsed['{{ $r['id'] }}']" aria-label="Buka/tutup {{ $r['name'] }}"><span x-text="collapsed['{{ $r['id'] }}'] ? '▸' : '▾'"></span></button>
                                    @else
                                        <span class="mr-1 inline-block w-4"></span>
                                    @endif
                                    <a class="hover:underline {{ $r['has_children'] ? 'font-semibold' : '' }} {{ $r['is_active'] ? '' : 'text-slate-400 line-through' }}" href="{{ route('finance.accounts.show', $r['id']) }}">{{ $r['code'] }} {{ $r['name'] }}</a>
                                    @if ($r['is_cash'])<x-ui.badge color="blue">kas</x-ui.badge>@endif
                                    @if ($r['is_contra'])<x-ui.badge color="amber">kontra</x-ui.badge>@endif
                                    @if (! $r['is_postable'])<x-ui.badge>grup</x-ui.badge>@endif
                                </td>
                                <td class="text-slate-600">{{ $typeLabels[$r['type']] }}</td>
                                <td class="text-right">@if ($r['is_postable'] || $r['has_children'])<x-ui.money :amount="$r['own']" :currency="$currency" :signed="true" />@endif</td>
                                <td class="text-right"><x-ui.money :amount="$r['total']" :currency="$currency" :signed="true" /></td>
                                @if ($canManage)
                                    <td class="whitespace-nowrap text-right"><button type="button" class="text-brand-700 hover:underline" @click="edit = (edit === '{{ $r['id'] }}' ? null : '{{ $r['id'] }}')">Ubah</button></td>
                                @endif
                            </tr>
                            @if ($canManage)
                                <tr x-show="edit === '{{ $r['id'] }}'" x-cloak class="bg-slate-50">
                                    <td colspan="5" class="p-3">
                                        <form method="POST" action="{{ route('finance.accounts.update', $r['id']) }}" class="grid gap-2 sm:grid-cols-4">
                                            @csrf @method('PUT')
                                            <div><label class="block text-xs text-slate-500" for="name-{{ $r['id'] }}">Nama</label><input id="name-{{ $r['id'] }}" name="name" value="{{ $r['name'] }}" maxlength="150" class="block w-full rounded-lg border-slate-300 text-sm"></div>
                                            <div><label class="block text-xs text-slate-500" for="desc-{{ $r['id'] }}">Deskripsi</label><input id="desc-{{ $r['id'] }}" name="description" maxlength="1000" class="block w-full rounded-lg border-slate-300 text-sm"></div>
                                            <div><label class="block text-xs text-slate-500" for="sort-{{ $r['id'] }}">Urutan</label><input id="sort-{{ $r['id'] }}" type="number" min="0" name="sort_order" class="block w-full rounded-lg border-slate-300 text-sm"></div>
                                            <div><label class="block text-xs text-slate-500" for="parent-{{ $r['id'] }}">Induk</label>
                                                <select id="parent-{{ $r['id'] }}" name="parent_id" class="block w-full rounded-lg border-slate-300 text-sm"><option value="">— tingkat atas —</option>@foreach ($rows as $p)@if ($p['type'] === $r['type'] && $p['id'] !== $r['id'])<option value="{{ $p['id'] }}" @selected($r['parent_id'] === $p['id'])>{{ $p['code'] }} {{ $p['name'] }}</option>@endif @endforeach</select></div>
                                            <div class="flex items-end gap-2 sm:col-span-4"><x-ui.button>Simpan</x-ui.button>
                                                <button type="submit" form="toggle-{{ $r['id'] }}" class="rounded-lg px-3 py-2 text-sm ring-1 ring-slate-300 hover:bg-white">{{ $r['is_active'] ? 'Nonaktifkan' : 'Aktifkan' }}</button></div>
                                        </form>
                                        <form id="toggle-{{ $r['id'] }}" method="POST" action="{{ route('finance.accounts.toggle', $r['id']) }}">@csrf<input type="hidden" name="active" value="{{ $r['is_active'] ? 0 : 1 }}"></form>
                                    </td>
                                </tr>
                            @endif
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
                        <div class="space-y-1"><label for="parent_id" class="block text-sm font-medium text-slate-700">Induk</label>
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
                        <div><label for="coa-file" class="block text-sm text-slate-700">Berkas XLSX/CSV</label><input id="coa-file" type="file" name="file" accept=".xlsx,.csv" required class="text-sm"></div>
                        <x-ui.button variant="secondary">Impor</x-ui.button>
                    </form>
                </x-ui.card>
            </div>
        @endif
    </div>

    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('coaTree', (parents) => ({
                q: '', edit: null, collapsed: {}, parents,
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
