<x-layouts.app title="Keluarga Aman" :wide="true">
    <x-ui.alert type="info">
        Lokasi hanya dibagikan atas persetujuan Anda, bisa dicabut kapan saja, dan tidak pernah dilacak diam-diam.
        <strong>Catatan:</strong> aplikasi web (PWA) tidak dapat melacak lokasi di latar belakang. Pembaruan hanya berjalan selama tab ini
        terbuka dan layar aktif; untuk pelacakan latar belakang diperlukan aplikasi seluler asli yang memakai API <code>POST /api/v1/location</code>.
    </x-ui.alert>

    <div class="grid gap-4 lg:grid-cols-2">
        {{-- Berbagi lokasi saya --}}
        <x-ui.card title="Berbagi lokasi saya" subtitle="Hanya orang yang Anda beri izin yang dapat melihat.">
            @if ($share)
                <div class="space-y-3"
                     x-data="locationSharer(@js(['url' => route('location.ping'), 'csrf' => csrf_token(), 'exact' => $share->precision_mode === 'exact']))">
                    <p class="text-sm">
                        <x-ui.badge color="green">Sedang berbagi</x-ui.badge>
                        {{ $share->precision_mode === 'exact' ? 'presisi tepat' : 'perkiraan (±1 km)' }}
                        @if ($share->expires_at) · berakhir {{ $share->expires_at->timezone(auth()->user()->timezone)->translatedFormat('d M H:i') }} @else · terus-menerus @endif
                        @if ($share->save_history) · riwayat disimpan @endif
                    </p>
                    <p class="text-sm text-slate-600" aria-live="polite">Status perangkat: <span x-text="status">menunggu</span> · terkirim <span x-text="sent">0</span> titik</p>
                    <p class="text-sm text-red-600" x-show="error" x-text="error" x-cloak role="alert"></p>
                    <form method="POST" action="{{ route('location.share.stop') }}">
                        @csrf @method('DELETE')
                        <x-ui.button variant="danger">Hentikan berbagi</x-ui.button>
                    </form>
                </div>
            @else
                <form method="POST" action="{{ route('location.share.start') }}" class="space-y-3">
                    @csrf
                    <x-ui.select name="precision" label="Presisi" :options="['exact' => 'Tepat', 'approx' => 'Perkiraan (±1 km)']" value="exact" />
                    <x-ui.select name="duration" label="Durasi berbagi" :options="$shareDurations" value="60" />
                    <label class="flex items-start gap-2 text-sm">
                        <input type="checkbox" name="save_history" value="1" class="mt-1 rounded border-slate-300">
                        <span>Simpan riwayat titik lokasi (hanya dapat dilihat penerima dengan izin riwayat; dihapus otomatis sesuai masa simpan).</span>
                    </label>
                    <x-ui.button>Mulai berbagi lokasi</x-ui.button>
                </form>
            @endif
        </x-ui.card>

        {{-- SOS --}}
        <x-ui.card title="Darurat" subtitle="Memberi tahu kontak darurat Anda dan mencatat insiden, walau berbagi langsung mati.">
            <form method="POST" action="{{ route('location.sos') }}" class="space-y-3"
                  x-data="sosForm()" @submit.prevent="submit($event)">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                <input type="hidden" name="kind" x-ref="kind" value="sos">
                <input type="hidden" name="latitude" x-ref="lat">
                <input type="hidden" name="longitude" x-ref="lng">
                <x-ui.textarea name="message" label="Pesan singkat (opsional)" :rows="2" />
                <div class="flex flex-wrap gap-2">
                    <x-ui.button variant="danger" name="kind" value="sos">Kirim SOS</x-ui.button>
                    <x-ui.button variant="secondary" name="kind" value="check_in">Saya aman (check-in)</x-ui.button>
                </div>
                <p class="text-xs text-slate-500" x-show="busy" x-cloak>Mengambil lokasi terkini…</p>
            </form>
            <div class="mt-3 text-sm">
                <h3 class="font-medium">Kontak darurat Anda</h3>
                @if ($contacts === [])
                    <p class="text-slate-500">Belum ada. Beri izin cakupan "Darurat" kepada anggota di bagian Persetujuan.</p>
                @else
                    <p>{{ implode(', ', $contacts) }}</p>
                @endif
            </div>
        </x-ui.card>
    </div>

    {{-- Lokasi anggota --}}
    <x-ui.card title="Lokasi anggota keluarga" subtitle="Hanya anggota yang memberi Anda izin dan sedang berbagi.">
        <div x-data="familyWatcher(@js(['url' => route('location.family'), 'initial' => array_map(fn ($l) => $l->toArray(), $locations)]))" class="space-y-3">
            <p x-show="changed" x-cloak class="rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-800">
                Ada pembaruan lokasi. <a href="{{ route('location.index') }}" class="font-medium underline">Muat ulang tampilan</a>
            </p>
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($locations as $loc)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div>
                            <span class="font-medium">{{ $loc->name }}</span>
                            @if (! $loc->sharing)
                                <x-ui.badge>tidak sedang berbagi</x-ui.badge>
                            @elseif ($loc->coordinates === null)
                                <x-ui.badge color="amber">menunggu titik pertama</x-ui.badge>
                            @else
                                <x-ui.badge color="green">berbagi</x-ui.badge>
                                @if ($loc->approximate)<x-ui.badge color="blue">perkiraan</x-ui.badge>@endif
                                <span class="block text-slate-500">
                                    {{ $loc->recordedAt?->timezone(auth()->user()->timezone)->translatedFormat('d M H:i') }}
                                    @if ($loc->accuracyM !== null) · akurasi ±{{ number_format($loc->accuracyM, 0) }} m @endif
                                    @if ($loc->batteryPct !== null) · baterai {{ $loc->batteryPct }}% @endif
                                </span>
                            @endif
                        </div>
                        @if ($loc->coordinates !== null)
                            <a href="{{ $loc->coordinates->openStreetMapUrl() }}" target="_blank" rel="noopener noreferrer"
                               class="text-brand-700 hover:underline">Buka di OpenStreetMap</a>
                        @endif
                    </li>
                @empty
                    <li class="py-3 text-slate-500">Belum ada anggota yang membagikan lokasinya kepada Anda.</li>
                @endforelse
            </ul>
        </div>
    </x-ui.card>

    {{-- Insiden darurat --}}
    @if ($incidents->isNotEmpty())
        <x-ui.card title="Insiden darurat">
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($incidents as $incident)
                    @php($mine = $incident->user_id === $userId)
                    <li class="space-y-1 py-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-ui.badge :color="$incident->kind === 'sos' ? 'red' : 'blue'">{{ $incident->kind === 'sos' ? 'SOS' : 'Check-in' }}</x-ui.badge>
                            <x-ui.badge :color="$incident->status === 'open' ? 'amber' : ($incident->status === 'resolved' ? 'green' : 'blue')">
                                {{ ['open' => 'terbuka', 'acknowledged' => 'diterima', 'resolved' => 'selesai'][$incident->status] }}
                            </x-ui.badge>
                            <span class="font-medium">{{ $mine ? 'Anda' : ($members[$incident->user_id] ?? 'Anggota') }}</span>
                            <span class="text-slate-500">{{ $incident->created_at->timezone(auth()->user()->timezone)->translatedFormat('d M H:i') }}</span>
                        </div>
                        @if ($incident->message)<p>{{ $incident->message }}</p>@endif
                        @if ($incident->latitude !== null && $incident->longitude !== null)
                            <a class="text-brand-700 hover:underline" target="_blank" rel="noopener noreferrer"
                               href="{{ \App\Modules\Location\Domain\Coordinates::of($incident->latitude, $incident->longitude)->openStreetMapUrl() }}">Buka lokasi di OpenStreetMap</a>
                        @elseif ($incident->scrubbed_at)
                            <p class="text-slate-500">Koordinat dihapus sesuai masa simpan.</p>
                        @else
                            <p class="text-slate-500">Lokasi tidak tersedia.</p>
                        @endif
                        <div class="flex gap-3">
                            @if (! $mine && $incident->status === 'open')
                                <form method="POST" action="{{ route('location.incidents.acknowledge', $incident->id) }}">@csrf<button class="text-emerald-700 hover:underline">Saya menerima</button></form>
                            @endif
                            @if ($incident->status !== 'resolved')
                                <form method="POST" action="{{ route('location.incidents.resolve', $incident->id) }}">@csrf<button class="text-slate-700 hover:underline">Tandai selesai</button></form>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif

    {{-- Persetujuan --}}
    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card title="Siapa boleh melihat saya" subtitle="Setiap izin dapat Anda cabut kapan saja; akses penerima langsung berhenti.">
            @include('location::partials.grants', ['grants' => $granted, 'members' => $members, 'subjectId' => $userId, 'ownerIsChild' => false])
        </x-ui.card>

        <x-ui.card title="Beri izin baru">
            @include('location::partials.grant-form', ['candidates' => $candidates, 'subjectId' => null, 'scopes' => $scopes, 'consentDurations' => $consentDurations, 'consentText' => $consentText, 'suffix' => 'me'])
        </x-ui.card>
    </div>

    @foreach ($children as $childId => $childName)
        <x-ui.card :title="'Anak yang Anda kelola: '.$childName" subtitle="Sebagai wali, Anda memberi atau mencabut persetujuan atas nama anak.">
            @include('location::partials.grants', ['grants' => $childGrants[$childId] ?? collect(), 'members' => $members, 'subjectId' => $childId, 'ownerIsChild' => true])
            <div class="mt-4 border-t border-slate-100 pt-4">
                @include('location::partials.grant-form', ['candidates' => array_diff_key($members, [$childId => true]), 'subjectId' => $childId, 'scopes' => $scopes, 'consentDurations' => $consentDurations, 'consentText' => $consentText, 'suffix' => $childId])
            </div>
        </x-ui.card>
    @endforeach

    <x-ui.card title="Dibagikan kepada saya">
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($received as $row)
                <li class="py-2">
                    <span class="font-medium">{{ $row['name'] }}</span>
                    @foreach ($row['scopes'] as $s)<x-ui.badge color="blue">{{ \App\Modules\Location\Domain\LocationScope::from($s)->label() }}</x-ui.badge>@endforeach
                    @if ($row['expires_at']) <span class="text-slate-500">· sampai {{ $row['expires_at']->timezone(auth()->user()->timezone)->translatedFormat('d M Y H:i') }}</span>@endif
                </li>
            @empty
                <li class="py-2 text-slate-500">Belum ada.</li>
            @endforelse
        </ul>
    </x-ui.card>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card title="Riwayat lokasi">
            <p class="text-sm text-slate-600">Riwayat dapat dilihat oleh Anda dan penerima dengan izin "Riwayat lokasi".</p>
            <a href="{{ route('location.history') }}" class="mt-2 inline-block text-sm text-brand-700 hover:underline">Buka riwayat</a>
        </x-ui.card>
        <x-ui.card title="Masa simpan riwayat">
            <form method="POST" action="{{ route('location.settings') }}" class="flex items-end gap-3">
                @csrf @method('PUT')
                <x-ui.input name="retention_days" type="number" label="Hari disimpan (1-365)" :value="$retentionDays" min="1" max="365" required />
                <x-ui.button variant="secondary">Simpan</x-ui.button>
            </form>
            @foreach ($children as $childId => $childName)
                <form method="POST" action="{{ route('location.settings') }}" class="mt-3 flex items-end gap-3">
                    @csrf @method('PUT')
                    <input type="hidden" name="subject_user_id" value="{{ $childId }}">
                    <div class="space-y-1">
                        <label for="retention-{{ $childId }}" class="block text-sm font-medium text-slate-700">Masa simpan {{ $childName }} (hari)</label>
                        <input id="retention-{{ $childId }}" name="retention_days" type="number" min="1" max="365" required
                               class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
                    </div>
                    <x-ui.button variant="secondary">Simpan</x-ui.button>
                </form>
            @endforeach
        </x-ui.card>
    </div>

    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('locationSharer', (cfg) => ({
                status: 'menunggu', error: null, buffer: [], sent: 0, watchId: null, timer: null,
                init() {
                    if (!('geolocation' in navigator)) { this.error = 'Peramban ini tidak mendukung geolokasi.'; return; }
                    this.status = 'meminta izin lokasi';
                    this.watchId = navigator.geolocation.watchPosition(
                        (p) => this.onPosition(p), (e) => this.onError(e),
                        { enableHighAccuracy: cfg.exact, maximumAge: 10000, timeout: 30000 });
                    this.timer = setInterval(() => this.flush(), 15000);
                    window.addEventListener('online', () => this.flush());
                },
                onPosition(p) {
                    this.error = null; this.status = 'aktif';
                    this.buffer.push({ latitude: p.coords.latitude, longitude: p.coords.longitude, accuracy: p.coords.accuracy,
                        speed: p.coords.speed, recorded_at: new Date(p.timestamp).toISOString() });
                    if (this.buffer.length >= 5) this.flush();
                },
                onError(e) {
                    if (e.code === 1) this.error = 'Izin lokasi ditolak di peramban. Aktifkan izin lokasi untuk situs ini, lalu muat ulang.';
                    else if (e.code === 2) this.error = 'Lokasi tidak tersedia (GPS/jaringan). Mencoba lagi...';
                    else this.error = 'Waktu habis saat membaca lokasi. Mencoba lagi...';
                    this.status = 'terganggu';
                },
                stopWatching() {
                    if (this.watchId !== null) navigator.geolocation.clearWatch(this.watchId);
                    clearInterval(this.timer); this.status = 'dihentikan';
                },
                async flush() {
                    if (!this.buffer.length) return;
                    if (!navigator.onLine) { this.status = 'offline, menyimpan sementara'; return; }
                    const batch = this.buffer.splice(0, 50);
                    try {
                        const r = await fetch(cfg.url, { method: 'POST', credentials: 'same-origin',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
                            body: JSON.stringify({ records: batch }) });
                        if (r.status === 422 || r.status === 403) { this.stopWatching(); this.error = 'Sesi berbagi telah berakhir. Muat ulang halaman.'; return; }
                        if (!r.ok) { this.buffer.unshift(...batch); this.status = 'gagal mengirim, mencoba lagi'; return; }
                        this.sent += batch.length; this.status = 'aktif';
                    } catch (e) { this.buffer.unshift(...batch); this.status = 'jaringan terputus, mencoba lagi'; }
                },
            }));

            Alpine.data('familyWatcher', (cfg) => ({
                changed: false,
                signature(list) { return list.map((d) => [d.user_id, d.sharing, d.recorded_at].join('|')).join(','); },
                init() {
                    const initial = this.signature(cfg.initial);
                    setInterval(async () => {
                        try {
                            const r = await fetch(cfg.url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
                            if (r.ok) { const j = await r.json(); if (this.signature(j.data) !== initial) this.changed = true; }
                        } catch (e) { /* jaringan putus: coba lagi pada siklus berikutnya */ }
                    }, 45000);
                },
            }));

            Alpine.data('sosForm', () => ({
                busy: false,
                submit(event) {
                    const form = event.target;
                    this.$refs.kind.value = (event.submitter && event.submitter.value) || 'sos';
                    const send = () => { this.busy = false; form.submit(); };
                    if (!('geolocation' in navigator)) { send(); return; }
                    this.busy = true;
                    navigator.geolocation.getCurrentPosition((p) => {
                        this.$refs.lat.value = p.coords.latitude; this.$refs.lng.value = p.coords.longitude; send();
                    }, () => send(), { enableHighAccuracy: true, timeout: 5000, maximumAge: 60000 });
                },
            }));
        });
    </script>
</x-layouts.app>
