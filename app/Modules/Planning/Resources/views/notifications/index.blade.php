<x-layouts.app title="Notifikasi">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-sm text-slate-600">{{ $unread }} belum dibaca.</p>
        <div class="flex gap-2">
            <a href="{{ route('notifications.index', $onlyUnread ? [] : ['unread' => 1]) }}" class="rounded-lg px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-100">{{ $onlyUnread ? 'Tampilkan semua' : 'Hanya belum dibaca' }}</a>
            @if ($unread > 0)
                <form method="POST" action="{{ route('notifications.read-all') }}">@csrf<x-ui.button variant="secondary">Tandai semua dibaca</x-ui.button></form>
            @endif
        </div>
    </div>

    <x-ui.card>
        <ul class="divide-y divide-slate-100">
            @forelse ($items as $n)
                <li class="flex items-start justify-between gap-3 py-3">
                    <div class="min-w-0">
                        <p class="text-sm {{ $n->read_at ? 'text-slate-600' : 'font-semibold' }}">{{ $n->title }}</p>
                        <p class="text-sm text-slate-500">{{ $n->body }}</p>
                        <p class="text-xs text-slate-400">{{ $n->created_at->diffForHumans() }}</p>
                    </div>
                    <div class="flex shrink-0 gap-2">
                        @if ($n->safeUrl())
                            <form method="POST" action="{{ route('notifications.read', $n->id) }}">@csrf<input type="hidden" name="open" value="1"><button class="text-sm text-brand-700 hover:underline">Buka</button></form>
                        @endif
                        @if (! $n->read_at)
                            <form method="POST" action="{{ route('notifications.read', $n->id) }}">@csrf<button class="text-sm text-slate-600 hover:underline">Tandai dibaca</button></form>
                        @endif
                    </div>
                </li>
            @empty
                <li class="py-3 text-sm text-slate-500">Tidak ada notifikasi.</li>
            @endforelse
        </ul>
        <div class="mt-3">{{ $items->links() }}</div>
    </x-ui.card>

    <x-ui.card title="Preferensi">
        <form method="POST" action="{{ route('notifications.preferences') }}" class="flex flex-wrap items-center gap-3 text-sm">@csrf @method('PUT')
            <label class="flex items-center gap-2"><input type="checkbox" name="email_enabled" value="1" @checked($emailEnabled) class="rounded"> Kirim juga notifikasi ke email saya</label>
            <x-ui.button variant="secondary">Simpan</x-ui.button>
        </form>
    </x-ui.card>
</x-layouts.app>
