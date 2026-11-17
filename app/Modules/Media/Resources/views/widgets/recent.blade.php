<x-ui.card title="Aktivitas & galeri">
    @if ($canActivities)
        <ul class="space-y-1 text-sm">
            @forelse ($activities as $a)
                <li class="flex justify-between gap-2"><a href="{{ route('activities.show', $a->id) }}" class="truncate hover:underline">{{ $a->title }}</a><span class="shrink-0 text-slate-500">{{ $a->starts_on->translatedFormat('d M Y') }}</span></li>
            @empty
                <li class="text-slate-400">Belum ada aktivitas.</li>
            @endforelse
        </ul>
        <a href="{{ route('activities.index') }}" class="mt-2 inline-block text-sm text-brand-700 hover:underline">Semua aktivitas</a>
    @endif
    @if ($mediaCount !== null)
        <p class="mt-2 text-sm text-slate-600">{{ $mediaCount }} media di <a href="{{ route('gallery.index') }}" class="text-brand-700 hover:underline">galeri</a>.</p>
    @endif
</x-ui.card>
