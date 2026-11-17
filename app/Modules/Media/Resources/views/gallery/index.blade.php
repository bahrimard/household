@php
    $typeLabels = ['photo' => 'Foto', 'video' => 'Video', 'audio' => 'Audio', 'document' => 'Dokumen', 'other' => 'Lainnya'];
    $classLabels = ['shared' => 'Dibagikan ke rumah tangga', 'private' => 'Pribadi (hanya saya)', 'highly_sensitive' => 'Sangat sensitif (hanya saya)'];
    $month = null;
@endphp
<x-layouts.app title="Galeri" :wide="true">
    <div class="flex flex-wrap items-center gap-2 text-sm">
        <a href="{{ route('gallery.albums') }}" class="rounded-lg px-3 py-1.5 ring-1 ring-slate-300 hover:bg-slate-100">Album</a>
        <a href="{{ route('activities.index') }}" class="rounded-lg px-3 py-1.5 ring-1 ring-slate-300 hover:bg-slate-100">Aktivitas</a>
        <a href="{{ route('gallery.storage') }}" class="rounded-lg px-3 py-1.5 ring-1 ring-slate-300 hover:bg-slate-100">Penyimpanan</a>
    </div>

    @if ($canUpload)
        <x-ui.card title="Unggah media" subtitle="Beberapa berkas sekaligus. Saat offline, berkas diantrekan di perangkat lalu dikirim otomatis saat online.">
            <form id="upload-form" method="POST" action="{{ route('gallery.upload') }}" enctype="multipart/form-data" class="space-y-3" data-household="{{ $householdId }}">
                @csrf
                <div class="space-y-1">
                    <label for="upload-files" class="block text-sm font-medium text-slate-700">Berkas (foto, video, audio, dokumen)</label>
                    <input id="upload-files" type="file" name="files[]" multiple required class="block w-full text-sm" accept="image/*,video/*,audio/*,.pdf,.txt,.docx,.xlsx,.pptx">
                </div>
                <div class="grid gap-3 md:grid-cols-3">
                    <x-ui.select name="classification" label="Privasi" :options="$classLabels" value="shared" />
                    <x-ui.select name="album_id" label="Album (opsional)" placeholder="—" :options="$albums->pluck('name', 'id')->all()" />
                    <x-ui.select name="activity_id" label="Aktivitas (opsional)" placeholder="—" :options="$activities->pluck('title', 'id')->all()" />
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <x-ui.button>Unggah</x-ui.button>
                    <span id="queue-status" class="text-sm text-slate-500" role="status" aria-live="polite"></span>
                    <button type="button" id="queue-sync" class="hidden rounded-lg px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-100">Sinkronkan antrean</button>
                </div>
            </form>
        </x-ui.card>
    @endif

    <form method="GET" action="{{ route('gallery.index') }}" class="grid gap-2 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 sm:grid-cols-2 lg:grid-cols-6">
        <x-ui.input name="q" label="Cari" :value="$filters['q'] ?? ''" />
        <x-ui.select name="type" label="Jenis" placeholder="Semua" :options="$typeLabels" :value="$filters['type'] ?? ''" />
        <x-ui.select name="album" label="Album" placeholder="Semua" :options="$albums->pluck('name', 'id')->all()" :value="$filters['album'] ?? ''" />
        <x-ui.select name="person" label="Pemilik" placeholder="Semua" :options="$members" :value="$filters['person'] ?? ''" />
        <x-ui.input name="from" type="date" label="Dari" :value="$filters['from'] ?? ''" />
        <x-ui.input name="to" type="date" label="Sampai" :value="$filters['to'] ?? ''" />
        <div class="sm:col-span-2 lg:col-span-6"><x-ui.button variant="secondary">Terapkan filter</x-ui.button></div>
    </form>

    @forelse ($items as $asset)
        @php($label = $asset->takenAt()->translatedFormat('F Y'))
        @if ($label !== $month)
            @if ($month !== null)</div>@endif
            @php($month = $label)
            <h2 class="mt-4 text-sm font-semibold text-slate-600">{{ $label }}</h2>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6">
        @endif
        <a href="{{ route('gallery.show', $asset->id) }}" class="group relative block overflow-hidden rounded-xl bg-slate-100 ring-1 ring-slate-200">
            @if ($asset->thumb_path && $asset->status === 'ready')
                <img src="{{ route('gallery.thumb', $asset->id) }}" alt="{{ $asset->caption ?: $asset->original_name }}" loading="lazy" class="aspect-square w-full object-cover">
            @else
                <div class="flex aspect-square w-full flex-col items-center justify-center gap-1 p-2 text-center text-xs text-slate-500">
                    <span class="text-2xl" aria-hidden="true">{{ ['photo' => '🖼', 'video' => '🎞', 'audio' => '🎧', 'document' => '📄'][$asset->type] ?? '📁' }}</span>
                    <span class="line-clamp-2 break-all">{{ $asset->original_name }}</span>
                </div>
            @endif
            <span class="absolute left-1 top-1 flex gap-1">
                @if ($asset->status !== 'ready')<x-ui.badge color="red">{{ $asset->status === 'quarantined' ? 'Karantina' : 'Gagal' }}</x-ui.badge>@endif
                @if ($asset->classification !== 'shared')<x-ui.badge color="amber">Privat</x-ui.badge>@endif
            </span>
        </a>
        @if ($loop->last)</div>@endif
    @empty
        <x-ui.card><p class="text-sm text-slate-500">Belum ada media. @if ($canUpload) Unggah foto atau video pertama keluarga Anda. @endif</p></x-ui.card>
    @endforelse

    <div>{{ $items->links() }}</div>

    @if ($canUpload)
    <script>
    (function () {
        var form = document.getElementById('upload-form');
        if (!form || !('indexedDB' in window)) return;
        var input = document.getElementById('upload-files');
        var status = document.getElementById('queue-status');
        var syncBtn = document.getElementById('queue-sync');
        var DB = 'hh-media-queue', STORE = 'files';

        function open() {
            return new Promise(function (resolve, reject) {
                var req = indexedDB.open(DB, 1);
                req.onupgradeneeded = function () { req.result.createObjectStore(STORE, { keyPath: 'id' }); };
                req.onsuccess = function () { resolve(req.result); };
                req.onerror = function () { reject(req.error); };
            });
        }
        function run(mode, fn) {
            return open().then(function (db) {
                return new Promise(function (resolve, reject) {
                    var tx = db.transaction(STORE, mode), store = tx.objectStore(STORE), result = fn(store);
                    tx.oncomplete = function () { resolve(result && 'result' in result ? result.result : undefined); };
                    tx.onerror = function () { reject(tx.error); };
                });
            });
        }
        function all() { return run('readonly', function (s) { return s.getAll(); }); }
        function uid() { return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random(); }
        function render() {
            return all().then(function (items) {
                var n = (items || []).length;
                status.textContent = n ? (n + ' berkas menunggu dikirim (tersimpan di perangkat ini).') : '';
                syncBtn.classList.toggle('hidden', !n);
            }).catch(function () {});
        }
        function meta() {
            var f = new FormData(form);
            return { classification: f.get('classification') || 'shared', album_id: f.get('album_id') || '', activity_id: f.get('activity_id') || '' };
        }
        function send(item) {
            var fd = new FormData();
            fd.append('files[]', item.blob, item.name);
            ['classification', 'album_id', 'activity_id'].forEach(function (k) { if (item.meta[k]) fd.append(k, item.meta[k]); });
            return fetch(form.action, {
                method: 'POST', body: fd, credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'X-Household-Id': form.dataset.household, 'Idempotency-Key': item.id }
            });
        }
        // 2xx, 422 (ditolak/duplikat) dan 4xx lain = selesai (dibuang dari antrean); jaringan/5xx = coba lagi nanti.
        function flush() {
            return all().then(function (items) {
                return (items || []).reduce(function (chain, item) {
                    return chain.then(function () {
                        return send(item).then(function (res) {
                            if (res.status < 500) { return run('readwrite', function (s) { return s.delete(item.id); }); }
                        }).catch(function () {});
                    });
                }, Promise.resolve());
            }).then(render).then(function () { if (navigator.onLine) { /* muat ulang daftar bila ada yang terkirim */ } });
        }

        form.addEventListener('submit', function (e) {
            var files = Array.prototype.slice.call(input.files || []);
            if (!files.length) return;
            e.preventDefault();
            var m = meta();
            Promise.all(files.map(function (file) {
                return run('readwrite', function (s) { return s.put({ id: uid(), name: file.name, blob: file, meta: m }); });
            })).then(function () { input.value = ''; return render(); })
              .then(function () { return navigator.onLine ? flush() : null; })
              .then(function () { return all(); })
              .then(function (rest) { if (!rest || !rest.length) { window.location.reload(); } });
        });
        syncBtn.addEventListener('click', function () { flush().then(function () { window.location.reload(); }); });
        window.addEventListener('online', function () { flush(); });
        render();
    })();
    </script>
    @endif
</x-layouts.app>
