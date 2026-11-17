<x-layouts.app :title="$album->name">
    @if ($album->description)<p class="text-sm text-slate-600">{{ $album->description }}</p>@endif
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6">
        @forelse ($items as $asset)
            <div class="relative overflow-hidden rounded-xl bg-slate-100 ring-1 ring-slate-200">
                <a href="{{ route('gallery.show', $asset->id) }}" class="block">
                    @if ($asset->thumb_path && $asset->status === 'ready')
                        <img src="{{ route('gallery.thumb', $asset->id) }}" alt="{{ $asset->caption ?: $asset->original_name }}" loading="lazy" class="aspect-square w-full object-cover">
                    @else
                        <div class="flex aspect-square items-center justify-center p-2 text-center text-xs text-slate-500 break-all">{{ $asset->original_name }}</div>
                    @endif
                </a>
                @if ($canEdit)
                    <form method="POST" action="{{ route('gallery.albums.items.destroy', [$album->id, $asset->id]) }}" class="absolute right-1 top-1">@csrf @method('DELETE')
                        <button class="rounded bg-white/90 px-1.5 text-xs text-red-600" aria-label="Keluarkan dari album">&times;</button></form>
                @endif
            </div>
        @empty
            <p class="col-span-full text-sm text-slate-500">Album kosong (atau isinya tidak dapat Anda lihat).</p>
        @endforelse
    </div>
    <div>{{ $items->links() }}</div>
    @if ($canEdit)
        <form method="POST" action="{{ route('gallery.albums.destroy', $album->id) }}" onsubmit="return confirm('Hapus album? Media tidak ikut terhapus.')">@csrf @method('DELETE')<x-ui.button variant="danger">Hapus album</x-ui.button></form>
    @endif
    <a href="{{ route('gallery.albums') }}" class="text-sm text-brand-700 hover:underline">&larr; Semua album</a>
</x-layouts.app>
