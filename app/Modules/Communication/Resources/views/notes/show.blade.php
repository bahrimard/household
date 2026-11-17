<x-layouts.app :title="$note->title">
    <x-ui.card>
        <div class="mb-3 flex flex-wrap items-center gap-2 text-xs text-slate-500">
            @if ($note->pinned)<x-ui.badge color="amber">disematkan</x-ui.badge>@endif
            @if ($note->classification === 'highly_sensitive')<x-ui.badge color="red">sangat sensitif</x-ui.badge>@endif
            @unless ($isOwner)<x-ui.badge color="blue">dibagikan kepada Anda (hanya baca)</x-ui.badge>@endunless
            <span>Diperbarui {{ $note->updated_at?->diffForHumans() }}</span>
        </div>
        <div class="whitespace-pre-wrap break-words text-sm text-slate-800">{{ $note->body }}</div>

        @if ($isOwner)
            <div class="mt-4 flex flex-wrap gap-2">
                <a href="{{ route('notes.edit', $note->id) }}" class="rounded-lg px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Ubah</a>
                <form method="POST" action="{{ route('notes.pin', $note->id) }}">@csrf<x-ui.button variant="secondary">{{ $note->pinned ? 'Lepas sematan' : 'Sematkan' }}</x-ui.button></form>
                @if ($note->hasPasscode())
                    <form method="POST" action="{{ route('notes.lock', $note->id) }}">@csrf<x-ui.button variant="secondary">Kunci sekarang</x-ui.button></form>
                @endif
                <form method="POST" action="{{ route('notes.destroy', $note->id) }}" onsubmit="return confirm('Hapus catatan ini?')">@csrf @method('DELETE')<x-ui.button variant="danger">Hapus</x-ui.button></form>
            </div>
        @endif
    </x-ui.card>

    @if ($isOwner)
        <x-ui.card title="Berbagi sementara" subtitle="Penerima hanya dapat membaca dan aksesnya berakhir otomatis. Setiap pembukaan dicatat.">
            <ul class="mb-4 divide-y divide-slate-100 text-sm">
                @forelse ($shares as $s)
                    <li class="flex items-center justify-between py-2">
                        <span>{{ $s['name'] }} <span class="text-xs text-slate-500">sampai {{ $s['expires_at'] ? \Illuminate\Support\Carbon::parse($s['expires_at'])->timezone(config('app.timezone'))->format('d M Y H:i') : 'dicabut' }}</span></span>
                        <form method="POST" action="{{ route('notes.share.revoke', [$note->id, $s['id']]) }}">@csrf @method('DELETE')<x-ui.button variant="secondary">Cabut</x-ui.button></form>
                    </li>
                @empty
                    <li class="py-2 text-slate-500">Belum dibagikan.</li>
                @endforelse
            </ul>
            @if ($candidates !== [])
                <form method="POST" action="{{ route('notes.share', $note->id) }}" class="grid gap-3 sm:grid-cols-4 sm:items-end">
                    @csrf
                    <x-ui.select name="user_id" label="Bagikan kepada" :options="$candidates" placeholder="Pilih anggota" />
                    <x-ui.input name="days" type="number" label="Hari" :value="$defaultDays" min="0" max="90" />
                    <x-ui.input name="hours" type="number" label="Jam" value="0" min="0" max="24" />
                    <x-ui.button>Bagikan</x-ui.button>
                </form>
            @endif
        </x-ui.card>
    @endif
</x-layouts.app>
