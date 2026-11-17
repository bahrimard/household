@php
    $roleColor = ['Pemilik Rumah Tangga' => 'amber', 'Administrator' => 'blue', 'Anggota' => 'green'];
@endphp
<x-layouts.app title="Keluarga" :subtitle="$household ? 'Keluarga di rumah tangga '.$household->name : null" :wide="true">
    <x-slot:actions>
        <a href="{{ route('family.tree') }}" class="btn btn-secondary"><x-ui.icon name="tree" size="h-4 w-4" /> Pohon keluarga</a>
        @if ($canManage)
            <a href="{{ route('family.relationships.create') }}" class="btn btn-secondary"><x-ui.icon name="link" size="h-4 w-4" /> Tambah relasi</a>
            <a href="{{ route('family.persons.create') }}" class="btn btn-primary"><x-ui.icon name="user-plus" size="h-4 w-4" /> Tambah orang</a>
        @endif
    </x-slot:actions>

    {{-- Ringkasan --}}
    <dl class="stat-grid" aria-label="Ringkasan keluarga">
        <div class="stat"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="home" /></span><div><dt>Anggota rumah tangga</dt><dd>{{ $stats['members'] }}</dd></div></div>
        <div class="stat"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="users" /></span><div><dt>Orang tercatat</dt><dd>{{ $stats['people'] }}</dd></div></div>
        <div class="stat"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="heart" /></span><div><dt>Relasi aktif</dt><dd>{{ $stats['relationships'] }}</dd></div></div>
        <div class="stat"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="calendar" /></span><div><dt>Almarhum</dt><dd>{{ $stats['deceased'] }}</dd></div></div>
    </dl>

    @if ($household?->description)
        <x-ui.card title="Tentang keluarga ini">
            <p class="whitespace-pre-line text-sm leading-relaxed text-zinc-700">{{ $household->description }}</p>
        </x-ui.card>
    @endif

    {{-- Susunan anggota rumah tangga --}}
    <x-ui.card title="Susunan anggota" subtitle="Anggota rumah tangga aktif. Pilih satu untuk melihat profilnya.">
        @if ($members->isEmpty())
            <div class="empty-state"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="users" /></span><p>Belum ada anggota.</p></div>
        @else
            <ul class="person-grid" aria-label="Anggota rumah tangga">
                @foreach ($members as $p)
                    @php($role = $roleByPerson[$p->id] ?? null)
                    <li>
                        <a class="person-card" href="{{ route('family.persons.show', $p->id) }}">
                            <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($p->full_name, 0, 1)) }}</span>
                            <span class="min-w-0">
                                <span class="row-title block">{{ $p->full_name }}</span>
                                <span class="row-meta mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1">
                                    @if ($role)<x-ui.badge :color="$roleColor[$role] ?? 'slate'">{{ $role }}</x-ui.badge>@endif
                                    @if ($p->is_deceased)<x-ui.badge>almarhum</x-ui.badge>@elseif ($p->birth_date)<span>{{ $p->birth_date->age }} tahun</span>@endif
                                </span>
                            </span>
                            <x-ui.icon name="chevron-right" size="h-4 w-4" class="chev" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.card>

    {{-- Semua orang --}}
    <x-ui.card title="Semua orang" subtitle="Anggota dan kerabat yang tercatat di keluarga.">
        <form method="GET" role="search" class="mb-5">
            <x-ui.input name="q" type="search" :value="$search" label="Cari nama" placeholder="Ketik nama…" />
        </form>
        <ul class="rows" aria-label="Daftar orang">
            @forelse ($people as $p)
                <li class="row" style="display:flex;flex-wrap:wrap">
                    <div class="row-main">
                        <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($p->full_name, 0, 1)) }}</span>
                        <div>
                            <a class="row-title link" href="{{ route('family.persons.show', $p->id) }}">{{ $p->full_name }}</a>
                            <p class="row-meta">{{ $p->birth_date ? 'Lahir '.$p->birth_date->translatedFormat('d M Y') : 'Tanggal lahir belum diisi' }}</p>
                        </div>
                    </div>
                    <div class="row-end">
                        @if ($p->is_deceased)<x-ui.badge>almarhum</x-ui.badge>@endif
                        @if (in_array($p->id, $memberIds))<x-ui.badge color="green">anggota</x-ui.badge>@endif
                    </div>
                </li>
            @empty
                <li class="empty-state"><span class="stat-icon" aria-hidden="true"><x-ui.icon name="users" /></span>
                    <p>{{ $search !== '' ? 'Tidak ada nama yang cocok.' : 'Belum ada data.' }}</p></li>
            @endforelse
        </ul>
    </x-ui.card>
</x-layouts.app>
