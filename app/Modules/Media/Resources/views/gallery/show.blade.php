@php
    $classLabels = ['shared' => 'Dibagikan ke rumah tangga', 'private' => 'Pribadi (hanya saya)', 'highly_sensitive' => 'Sangat sensitif (hanya saya)', 'restricted' => 'Terbatas'];
    $statusLabels = ['ready' => 'Siap', 'quarantined' => 'Dikarantina', 'failed' => 'Gagal', 'uploading' => 'Mengunggah'];
    $jobLabels = ['queued' => 'Antre', 'processing' => 'Diproses', 'done' => 'Selesai', 'failed' => 'Gagal'];
    $kb = fn (int $b) => $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.').' MB' : number_format(max(1, $b / 1024), 0, ',', '.').' KB';
@endphp
<x-layouts.app :title="$asset->original_name" :back="route('gallery.index')" back-label="Galeri">
    <x-ui.card>
        @if ($canManage)
            <x-slot:actions>
                <button type="button" class="btn btn-primary" command="show-modal" commandfor="dlg-media-edit"><x-ui.icon name="pencil" size="h-4 w-4" /> Ubah data</button>
            </x-slot:actions>
        @endif
        @if ($asset->status === 'ready')
            @if ($asset->type === 'photo' && in_array($asset->mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true))
                <img src="{{ route('gallery.file', $asset->id) }}" alt="{{ $asset->caption ?: $asset->original_name }}" class="mx-auto max-h-[70vh] rounded-lg">
            @elseif ($asset->type === 'video' && str_starts_with($asset->mime, 'video/'))
                <video controls preload="metadata" class="mx-auto max-h-[70vh] w-full rounded-lg bg-black"><source src="{{ route('gallery.file', $asset->id) }}" type="{{ $asset->mime }}">Peramban Anda tidak mendukung pemutar video.</video>
            @elseif ($asset->type === 'audio')
                <audio controls preload="metadata" class="w-full"><source src="{{ route('gallery.file', $asset->id) }}" type="{{ $asset->mime }}"></audio>
            @endif
        @else
            <x-ui.alert type="warning">Status media: {{ $statusLabels[$asset->status] ?? $asset->status }}. Berkas tidak dapat dibuka atau diunduh.</x-ui.alert>
        @endif

        <dl class="mt-4 grid gap-2 text-sm sm:grid-cols-2">
            <dt class="text-slate-500">Nama berkas</dt><dd class="break-all">{{ $asset->original_name }}</dd>
            <dt class="text-slate-500">Jenis / ukuran</dt><dd>{{ $asset->type }} · {{ $asset->mime }} · {{ $kb($asset->size) }}</dd>
            <dt class="text-slate-500">Tanggal</dt><dd>{{ $asset->takenAt()->translatedFormat('d F Y H:i') }}@if (! $asset->captured_at) <span class="text-slate-600">(waktu unggah)</span>@endif</dd>
            <dt class="text-slate-500">Privasi</dt><dd><x-ui.badge :color="$asset->classification === 'shared' ? 'green' : 'amber'">{{ $classLabels[$asset->classification] ?? $asset->classification }}</x-ui.badge></dd>
            <dt class="text-slate-500">Status</dt><dd>{{ $statusLabels[$asset->status] ?? $asset->status }}</dd>
            @if ($meta?->width)<dt class="text-slate-500">Dimensi</dt><dd>{{ $meta->width }} × {{ $meta->height }} px</dd>@endif
            @if ($meta && ! empty($meta->exif))
                <dt class="text-slate-500">Kamera</dt><dd>{{ trim(($meta->exif['Make'] ?? '').' '.($meta->exif['Model'] ?? '')) ?: '—' }}</dd>
            @endif
            @if ($showGps && $meta && $meta->gps_lat !== null)
                <dt class="text-slate-500">Lokasi (GPS)</dt><dd>{{ $meta->gps_lat }}, {{ $meta->gps_lng }} <span class="text-xs text-slate-600">hanya terlihat oleh Anda</span></dd>
            @endif
            @if ($activity)<dt class="text-slate-500">Aktivitas</dt><dd><a class="text-brand-700 hover:underline" href="{{ route('activities.show', $activity->id) }}">{{ $activity->title }}</a></dd>@endif
        </dl>
        @if ($asset->caption)<p class="mt-3 whitespace-pre-line text-sm">{{ $asset->caption }}</p>@endif

        @if ($asset->status === 'ready')
            <div class="mt-4 flex flex-wrap gap-2">
                <a href="{{ route('gallery.download', $asset->id) }}" class="btn btn-secondary">Unduh</a>
                @if ($canManage)
                    <form method="POST" action="{{ route('gallery.destroy', $asset->id) }}" onsubmit="return confirm('Hapus media ini secara permanen?')">@csrf @method('DELETE')<x-ui.button variant="danger">Hapus</x-ui.button></form>
                @endif
            </div>
        @elseif ($canManage)
            <form method="POST" action="{{ route('gallery.destroy', $asset->id) }}" class="mt-4" onsubmit="return confirm('Hapus media ini secara permanen?')">@csrf @method('DELETE')<x-ui.button variant="danger">Hapus</x-ui.button></form>
        @endif
    </x-ui.card>

    @if ($canManage)
        <x-ui.dialog id="dlg-media-edit" title="Ubah data media" subtitle="{{ $asset->original_name }}" class="ui-dialog-wide" :open="$errors->any() && old('_dialog') === 'media-edit'">
            <form method="POST" action="{{ route('gallery.update', $asset->id) }}" class="space-y-3">@csrf @method('PUT')
                <input type="hidden" name="_dialog" value="media-edit">
                <x-ui.textarea name="caption" label="Keterangan" :value="$asset->caption" />
                <x-ui.select name="classification" label="Privasi" :options="['shared' => $classLabels['shared'], 'private' => $classLabels['private'], 'highly_sensitive' => $classLabels['highly_sensitive']]" :value="$asset->classification" />
                <div class="ui-dialog__foot"><button type="submit" formmethod="dialog" formnovalidate class="btn btn-secondary">Batal</button><x-ui.button><x-ui.icon name="check" size="h-4 w-4" /> Simpan</x-ui.button></div>
            </form>
            <form method="POST" action="{{ route('gallery.activity', $asset->id) }}" class="mt-4 flex flex-wrap items-end gap-2">@csrf @method('PUT')
                <x-ui.select name="activity_id" label="Tautkan ke aktivitas" placeholder="— tidak ada —" :options="$activities->pluck('title', 'id')->all()" :value="$asset->activity_id" />
                <x-ui.button variant="secondary">Simpan tautan</x-ui.button>
            </form>
        </x-ui.dialog>

        <x-ui.card title="Berbagi" subtitle="Berbagi hanya memberi hak lihat. Owner/admin tidak otomatis dapat melihat media pribadi.">
            <ul class="space-y-1 text-sm">
                @forelse ($shares as $s)
                    <li class="flex items-center justify-between gap-2"><span>{{ $shareNames[$s->person_id]->fullName ?? 'Anggota' }}</span>
                        <form method="POST" action="{{ route('gallery.unshare', [$asset->id, $s->id]) }}">@csrf @method('DELETE')<button class="text-xs text-red-700 hover:underline">Cabut</button></form></li>
                @empty
                    <li class="text-slate-600">Belum dibagikan secara khusus.</li>
                @endforelse
            </ul>
            <form method="POST" action="{{ route('gallery.share', $asset->id) }}" class="mt-3 flex flex-wrap items-end gap-2">@csrf
                <x-ui.select name="person_id" label="Bagikan kepada" :options="$members" />
                <x-ui.button variant="secondary">Bagikan</x-ui.button>
            </form>
        </x-ui.card>
    @endif

    @if ($canUpload)
        <x-ui.card title="Album">
            <form method="POST" action="{{ $albums->isEmpty() ? '#' : route('gallery.albums.items.store', $albums->first()->id) }}" class="flex flex-wrap items-end gap-2" id="album-form">@csrf
                <input type="hidden" name="asset_id" value="{{ $asset->id }}">
                <div class="space-y-1">
                    <label for="album-select" class="field-label">Tambahkan ke album</label>
                    <select id="album-select" class="block rounded-lg border-slate-300 text-sm" onchange="this.form.action = this.value">
                        @foreach ($albums as $a)<option value="{{ route('gallery.albums.items.store', $a->id) }}">{{ $a->name }}{{ in_array($a->id, $inAlbums, true) ? ' (sudah)' : '' }}</option>@endforeach
                    </select>
                </div>
                <x-ui.button variant="secondary">Tambah</x-ui.button>
            </form>
        </x-ui.card>
    @endif

    @if ($asset->type === 'video' && $asset->status === 'ready' && $canUpload)
        <x-ui.card title="YouTube" subtitle="Berkas asli tetap tersimpan di arsip ini; YouTube bukan satu-satunya cadangan.">
            @if (! $youtube['available'])
                <p class="text-sm text-slate-500">Integrasi belum aktif.</p>
            @elseif (! $youtube['connected'])
                <p class="text-sm text-slate-500">Akun YouTube Anda belum terhubung.</p>
            @else
                <form method="POST" action="{{ route('gallery.youtube', $asset->id) }}" class="grid gap-3 md:grid-cols-2">@csrf
                    <x-ui.input name="title" label="Judul" :value="$asset->original_name" maxlength="100" required />
                    <x-ui.select name="privacy" label="Privasi YouTube" :options="['private' => 'Pribadi', 'unlisted' => 'Tidak terdaftar', 'public' => 'Publik']" value="private" />
                    <div class="md:col-span-2"><x-ui.textarea name="description" label="Deskripsi" /></div>
                    <label class="flex items-center gap-2 text-sm md:col-span-2"><input type="checkbox" name="consent" value="1" class="rounded" required> Saya mengizinkan aplikasi mengunggah video ini ke akun YouTube saya.</label>
                    <div><x-ui.button>Jadwalkan unggahan</x-ui.button></div>
                </form>
            @endif
        </x-ui.card>
    @endif

    @if ($links->isNotEmpty() || $jobs->isNotEmpty())
        <x-ui.card title="Tautan eksternal & unggahan">
            <ul class="space-y-1 text-sm">
                @foreach ($links as $l)
                    <li>{{ $l->provider }}: @if ($l->safeUrl())<a href="{{ $l->safeUrl() }}" rel="noopener noreferrer" target="_blank" class="text-brand-700 hover:underline">{{ $l->title ?: $l->external_id }}</a>@else {{ $l->title ?: $l->external_id }} @endif
                        <x-ui.badge>{{ $l->privacy }}</x-ui.badge> <x-ui.badge>{{ $l->status }}</x-ui.badge></li>
                @endforeach
                @foreach ($jobs as $j)
                    <li class="flex flex-wrap items-center gap-2">Unggahan {{ $j->target }}: <x-ui.badge :color="$j->status === 'failed' ? 'red' : ($j->status === 'done' ? 'green' : 'blue')">{{ $jobLabels[$j->status] ?? $j->status }}</x-ui.badge>
                        <span class="text-slate-500">percobaan {{ $j->attempts }}/{{ $j->max_attempts }}</span>
                        @if ($j->last_error)<span class="text-xs text-red-700">{{ $j->last_error }}</span>@endif
                        @if ($j->status === 'failed')
                            <form method="POST" action="{{ route('gallery.uploads.retry', $j->id) }}">@csrf<button class="text-xs text-brand-700 hover:underline">Coba lagi</button></form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif
    <a href="{{ route('gallery.index') }}" class="text-sm text-brand-700 hover:underline">&larr; Kembali ke galeri</a>
</x-layouts.app>
