<x-layouts.app title="Riwayat lokasi" :wide="true">
    <x-ui.card :title="'Riwayat: '.($isSelf ? 'Anda' : $subjectName)" subtitle="Hanya titik yang direkam saat sesi berbagi dengan riwayat aktif, dan masih dalam masa simpan.">
        <form method="GET" action="{{ route('location.history') }}" class="mb-4 grid gap-3 sm:grid-cols-4">
            <div class="space-y-1">
                <label for="subject" class="field-label">Anggota</label>
                <select id="subject" name="subject" class="block w-full rounded-lg border-slate-300 text-sm">
                    @foreach ($subjects as $uid => $name)<option value="{{ $uid }}" @selected($uid === $subject)>{{ $name }}</option>@endforeach
                </select>
            </div>
            <x-ui.input name="from" type="date" label="Dari" :value="request('from')" />
            <x-ui.input name="to" type="date" label="Sampai" :value="request('to')" />
            <div class="flex items-end"><x-ui.button variant="secondary">Tampilkan</x-ui.button></div>
        </form>

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-slate-500"><tr><th scope="col" class="py-2">Waktu</th><th scope="col">Akurasi</th><th scope="col">Baterai</th><th scope="col">Peta</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($records as $r)
                    <tr>
                        <td class="py-2">{{ $r->recorded_at->timezone(auth()->user()->timezone)->translatedFormat('d M Y H:i:s') }}</td>
                        <td>@if ($r->accuracy_m !== null)±{{ number_format($r->accuracy_m, 0) }} m @else - @endif</td>
                        <td>@if ($r->battery_pct !== null){{ $r->battery_pct }}% @else - @endif</td>
                        <td><a class="text-brand-700 hover:underline" target="_blank" rel="noopener noreferrer"
                               href="{{ \App\Modules\Location\Domain\Coordinates::of($r->latitude, $r->longitude)->openStreetMapUrl() }}">Buka di OpenStreetMap</a></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-4 text-slate-500">Belum ada riwayat pada rentang ini.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs text-slate-500">Menampilkan paling banyak {{ \App\Modules\Location\Application\HistoryQuery::MAX_ROWS }} titik terbaru.</p>
        <a href="{{ route('location.index') }}" class="mt-2 inline-block text-sm text-brand-700 hover:underline">Kembali ke Keluarga Aman</a>
    </x-ui.card>
</x-layouts.app>
