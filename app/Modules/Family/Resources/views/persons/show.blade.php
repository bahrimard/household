@php
    $relations = collect()
        ->merge(collect($parents)->map(fn ($n) => $n + ['group' => 'Orang tua']))
        ->merge(collect($spouses)->map(fn ($n) => $n + ['group' => 'Pasangan']))
        ->merge(collect($children)->map(fn ($n) => $n + ['group' => 'Anak']))
        ->merge(collect($others)->map(fn ($n) => $n + ['group' => 'Relasi lain']))
        ->groupBy('group');
    $age = $person->birth_date && ! $person->is_deceased ? $person->birth_date->age : null;
@endphp
<x-layouts.app :title="$person->full_name" :subtitle="$person->nickname ? 'Biasa dipanggil '.$person->nickname : null" :back="route('family.index')" back-label="Keluarga" :wide="true">
    <x-slot:actions>
        <a href="{{ route('family.tree', $person->id) }}" class="btn btn-secondary"><x-ui.icon name="tree" size="h-4 w-4" /> Lihat pohon</a>
        @if ($canEdit)
            <a href="{{ route('family.persons.edit', $person->id) }}" class="btn btn-primary"><x-ui.icon name="pencil" size="h-4 w-4" /> Ubah data</a>
        @endif
    </x-slot:actions>

    <div class="grid gap-6 lg:grid-cols-5">
        <div class="space-y-6 lg:col-span-3">
            <x-ui.card title="Profil">
                <div class="mb-5 flex flex-wrap items-center gap-3">
                    <span class="avatar" style="width:3.25rem;height:3.25rem;font-size:1.25rem" aria-hidden="true">{{ mb_strtoupper(mb_substr($person->full_name, 0, 1)) }}</span>
                    <ul class="flex flex-wrap gap-2" aria-label="Status">
                        @if ($person->is_deceased)<li><x-ui.badge>almarhum</x-ui.badge></li>@endif
                        @foreach ($households as $h)<li><x-ui.badge color="green">{{ $h->role }} · {{ $h->household }}</x-ui.badge></li>@endforeach
                    </ul>
                </div>
                <dl class="detail-list">
                    <div><dt>Nama lengkap</dt><dd>{{ $person->full_name }}</dd></div>
                    <div><dt>Nama panggilan</dt><dd @unless ($person->nickname) class="is-empty" @endunless>{{ $person->nickname ?: 'Belum diisi' }}</dd></div>
                    <div><dt>Jenis kelamin</dt><dd @unless ($genderLabel) class="is-empty" @endunless>{{ $genderLabel ?: 'Belum diisi' }}</dd></div>
                    <div><dt>Tanggal lahir</dt><dd @unless ($person->birth_date) class="is-empty" @endunless>{{ $person->birth_date ? $person->birth_date->translatedFormat('d F Y') : 'Belum diisi' }}@if ($age !== null) <span class="row-meta">({{ $age }} tahun)</span>@endif</dd></div>
                    @if ($person->is_deceased || $person->death_date)
                        <div><dt>Tanggal wafat</dt><dd @unless ($person->death_date) class="is-empty" @endunless>{{ $person->death_date ? $person->death_date->translatedFormat('d F Y') : 'Belum diisi' }}</dd></div>
                    @endif
                    <div><dt>Catatan</dt><dd @unless ($person->notes) class="is-empty" @endunless>{{ $person->notes ?: 'Belum diisi' }}</dd></div>
                </dl>
            </x-ui.card>
        </div>

        <div class="space-y-6 lg:col-span-2">
            <x-ui.card title="Relasi keluarga" subtitle="Yang terhubung langsung.">
                @if ($canManage)
                    <x-slot:actions>
                        <a href="{{ route('family.relationships.create', ['from' => $person->id]) }}" class="btn btn-secondary btn-sm"><x-ui.icon name="plus" size="h-4 w-4" /> Relasi</a>
                    </x-slot:actions>
                @endif
                @forelse ($relations as $group => $nodes)
                    <h3 class="mb-2 mt-4 text-xs font-semibold uppercase tracking-wide text-zinc-600 first:mt-0">{{ $group }}</h3>
                    <ul class="person-grid" style="grid-template-columns:1fr" aria-label="{{ $group }}">
                        @foreach ($nodes as $n)
                            <li>
                                <a class="person-card" href="{{ route('family.persons.show', $n['id']) }}">
                                    <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($n['name'], 0, 1)) }}</span>
                                    <span class="min-w-0">
                                        <span class="row-title block">{{ $n['name'] }}</span>
                                        <span class="row-meta">{{ $n['relation']['label'] ?? '' }}@if ($n['is_deceased']) · almarhum @endif</span>
                                    </span>
                                    <x-ui.icon name="chevron-right" size="h-4 w-4" class="chev" />
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @empty
                    <div class="empty-state"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="heart" /></span><p>Belum ada relasi tercatat.</p></div>
                @endforelse
            </x-ui.card>
        </div>
    </div>
</x-layouts.app>
