<x-layouts.app title="Jejak akses darurat">
    @include('legacy::partials.tabs')
    <x-ui.card subtitle="Riwayat permintaan, keputusan, dan pembukaan dokumen. Catatan ini tidak dapat diubah.">
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($events as $e)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span>{{ $labels[$e['event']] ?? $e['event'] }} <span class="text-xs text-slate-500">oleh {{ $e['actor'] }}</span></span>
                    <time class="text-xs text-slate-500" datetime="{{ $e['created_at'] }}">{{ \Illuminate\Support\Carbon::parse($e['created_at'])->timezone(config('app.timezone'))->format('d M Y H:i') }}</time>
                </li>
            @empty
                <li class="py-4 text-slate-500">Belum ada jejak.</li>
            @endforelse
        </ul>
    </x-ui.card>
</x-layouts.app>
