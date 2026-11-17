<x-layouts.app title="Pohon keluarga: {{ $tree['root']['name'] }}" :wide="true">
    <div x-data="{ q: '' }" class="space-y-4">
        <x-ui.card>
            <div class="flex flex-wrap items-end gap-3">
                <div class="min-w-[12rem] flex-1">
                    <label class="field-label" for="tree-search">Cari di pohon</label>
                    <input id="tree-search" x-model="q" type="search" placeholder="Nama…" class="mt-1 block w-full rounded-lg border-slate-300 text-sm">
                </div>
                <form method="GET" class="flex items-end gap-2">
                    <div>
                        <label class="field-label" for="type-filter">Filter relasi</label>
                        <select id="type-filter" name="type" class="mt-1 rounded-lg border-slate-300 text-sm" onchange="this.form.submit()">
                            <option value="">Semua</option>
                            @foreach ($types as $key => $label)<option value="{{ $key }}" @selected($typeFilter === $key)>{{ $label }}</option>@endforeach
                        </select>
                    </div>
                </form>
                @if ($canEdit)
                    <a href="{{ route('family.persons.show', $personId) }}" class="btn btn-secondary">Lihat profil</a>
                    <a href="{{ route('family.persons.edit', $personId) }}" class="btn btn-secondary">Ubah data</a>
                    <a href="{{ route('family.relationships.create', ['from' => $personId]) }}" class="btn btn-primary">Tambah relasi</a>
                @endif
            </div>
        </x-ui.card>

        @if (! empty($tree['ancestors']))
            <x-ui.card title="Leluhur" subtitle="Orang tua dan wali; satu orang bisa memiliki banyak orang tua.">
                @foreach ($tree['ancestors'] as $level => $nodes)
                    <div class="mb-2">
                        <p class="text-xs uppercase tracking-wide text-slate-600">Tingkat {{ $level }}</p>
                        <ul class="flex flex-wrap gap-2 text-sm">
                            @foreach ($nodes as $n)
                                <li x-show="!q || '{{ \Illuminate\Support\Str::lower(addslashes($n['name'])) }}'.includes(q.toLowerCase())">
                                    <a class="rounded-full bg-slate-100 px-3 py-1 hover:bg-slate-200" href="{{ route('family.tree', $n['id']) }}">{{ $n['name'] }}</a>
                                    <span class="text-xs text-slate-500">{{ $n['relation']['label'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </x-ui.card>
        @endif

        <x-ui.card title="Keturunan & pasangan" subtitle="Klik panah untuk membuka/menutup cabang.">
            <ul class="space-y-1">
                @include('family::tree.node', ['node' => $tree['descendants'], 'households' => $households, 'canEdit' => $canEdit, 'root' => true])
            </ul>
        </x-ui.card>

        <x-ui.card title="Linimasa relasi">
            <ol class="space-y-1 text-sm">
                @forelse ($timeline as $e)
                    <li><span class="tabular-nums text-slate-500">{{ \App\Shared\Support\Format::date($e['date']) }}</span> — {{ $e['text'] }}</li>
                @empty
                    <li class="text-slate-500">Belum ada tanggal relasi yang tercatat.</li>
                @endforelse
            </ol>
        </x-ui.card>
    </div>
</x-layouts.app>
