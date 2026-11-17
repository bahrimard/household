<x-layouts.app title="Penyimpanan media">
    <x-ui.card title="Penyedia penyimpanan" subtitle="Disk bawaan aplikasi: {{ $defaultDisk }}. Berkas tidak pernah dilayani lewat URL publik.">
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($providers as $p)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span>{{ $p->name }} <x-ui.badge>{{ $p->kind === 's3' ? 'S3-kompatibel' : 'Lokal' }}</x-ui.badge> @if ($p->is_default)<x-ui.badge color="green">Bawaan</x-ui.badge>@endif</span>
                    <span class="flex gap-2">
                        @unless ($p->is_default)
                            <form method="POST" action="{{ route('gallery.storage.default', $p->id) }}">@csrf<button class="text-xs text-brand-700 hover:underline">Jadikan bawaan</button></form>
                        @endunless
                        <form method="POST" action="{{ route('gallery.storage.destroy', $p->id) }}" onsubmit="return confirm('Hapus penyedia ini?')">@csrf @method('DELETE')<button class="text-xs text-red-700 hover:underline">Hapus</button></form>
                    </span>
                </li>
            @empty
                <li class="py-2 text-slate-500">Belum ada penyedia khusus; memakai disk bawaan aplikasi.</li>
            @endforelse
        </ul>
    </x-ui.card>
    <x-ui.card title="Tambah penyedia">
        <form method="POST" action="{{ route('gallery.storage.store') }}" class="grid gap-3 md:grid-cols-2" autocomplete="off">@csrf
            <x-ui.input name="name" label="Nama" required />
            <x-ui.select name="kind" label="Jenis" :options="['local' => 'Lokal (disk bawaan)', 's3' => 'S3-kompatibel (AWS S3, Cloudflare R2, dll.)']" />
            <x-ui.input name="key" label="Access key" />
            <x-ui.input name="secret" type="password" label="Secret key" help="Disimpan terenkripsi; tidak pernah ditampilkan lagi." />
            <x-ui.input name="bucket" label="Bucket" />
            <x-ui.input name="region" label="Region" />
            <x-ui.input name="endpoint" label="Endpoint (https)" help="Kosongkan untuk AWS S3." />
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_default" value="1" class="rounded"> Jadikan bawaan untuk unggahan baru</label>
            <div><x-ui.button>Simpan</x-ui.button></div>
        </form>
    </x-ui.card>
    <a href="{{ route('gallery.index') }}" class="text-sm text-brand-700 hover:underline">&larr; Galeri</a>
</x-layouts.app>
