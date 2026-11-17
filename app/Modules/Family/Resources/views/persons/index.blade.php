<x-layouts.app title="Keluarga">
    <x-ui.card>
        <x-slot:actions>
            <a href="{{ route('family.tree') }}" class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Pohon keluarga</a>
            @if ($canManage)
                <a href="{{ route('family.persons.create') }}" class="rounded-lg bg-brand-600 px-3 py-1.5 text-sm text-white hover:bg-brand-700">Tambah person</a>
                <a href="{{ route('family.relationships.create') }}" class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Tambah relasi</a>
            @endif
        </x-slot:actions>
        <form method="GET" class="mb-4"><x-ui.input name="q" :value="$search" placeholder="Cari nama…" /></form>
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($people as $p)
                <li class="flex items-center justify-between py-2">
                    <a class="font-medium text-brand-700 hover:underline" href="{{ route('family.tree', $p->id) }}">{{ $p->full_name }}</a>
                    <span class="flex items-center gap-2 text-slate-500">
                        @if ($p->is_deceased)<x-ui.badge>almarhum</x-ui.badge>@endif
                        @if (in_array($p->id, $memberIds))<x-ui.badge color="green">anggota</x-ui.badge>@endif
                        {{ $p->birth_date?->translatedFormat('d M Y') }}
                    </span>
                </li>
            @empty
                <li class="py-4 text-slate-500">Belum ada data.</li>
            @endforelse
        </ul>
    </x-ui.card>
</x-layouts.app>
