<x-layouts.app title="Album">
    @if ($canUpload)
        <x-ui.card title="Album baru">
            <form method="POST" action="{{ route('gallery.albums.store') }}" class="grid gap-3 md:grid-cols-3">@csrf
                <x-ui.input name="name" label="Nama album" required maxlength="160" />
                <x-ui.input name="description" label="Deskripsi" />
                <div class="flex items-end"><x-ui.button>Buat album</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($albums as $a)
            <a href="{{ route('gallery.albums.show', $a->id) }}" class="block rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 hover:ring-brand-500">
                <p class="font-medium">{{ $a->name }}</p>
                <p class="text-sm text-slate-500">{{ $a->visible_count }} media</p>
                @if ($a->description)<p class="mt-1 line-clamp-2 text-xs text-slate-500">{{ $a->description }}</p>@endif
            </a>
        @empty
            <x-ui.card><p class="text-sm text-slate-500">Belum ada album.</p></x-ui.card>
        @endforelse
    </div>
    <a href="{{ route('gallery.index') }}" class="text-sm text-brand-700 hover:underline">&larr; Galeri</a>
</x-layouts.app>
