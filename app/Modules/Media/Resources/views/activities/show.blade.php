<x-layouts.app :title="$activity->title" :wide="true">
    <div class="flex flex-wrap gap-2 text-sm">
        <a href="{{ route('activities.report', $activity->id) }}" class="rounded-lg bg-brand-600 px-3 py-1.5 font-medium text-white hover:bg-brand-700">Laporan akhir</a>
        <a href="{{ route('activities.report.pdf', $activity->id) }}" class="rounded-lg px-3 py-1.5 ring-1 ring-slate-300 hover:bg-slate-50">Unduh PDF</a>
        @if ($canManage)<a href="{{ route('activities.edit', $activity->id) }}" class="rounded-lg px-3 py-1.5 ring-1 ring-slate-300 hover:bg-slate-50">Ubah</a>@endif
        @if ($canDelete)
            <form method="POST" action="{{ route('activities.destroy', $activity->id) }}" onsubmit="return confirm('Hapus aktivitas? Media tidak ikut terhapus.')">@csrf @method('DELETE')<x-ui.button variant="danger">Hapus</x-ui.button></form>
        @endif
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card class="lg:col-span-2">@include('media::activities._body')</x-ui.card>

        <div class="space-y-4">
            @if ($media !== [])
                <x-ui.card title="Galeri aktivitas">
                    <div class="grid grid-cols-3 gap-2">
                        @foreach (array_slice($media, 0, 9) as $m)
                            <a href="{{ route('gallery.show', $m->id) }}" class="block overflow-hidden rounded-lg bg-slate-100">
                                @if ($m->thumb_path)<img src="{{ route('gallery.thumb', $m->id) }}" alt="{{ $m->original_name }}" loading="lazy" class="aspect-square w-full object-cover">
                                @else<span class="flex aspect-square items-center justify-center p-1 text-center text-[10px] break-all text-slate-500">{{ $m->original_name }}</span>@endif
                            </a>
                        @endforeach
                    </div>
                </x-ui.card>
            @endif

            @if ($canManage)
                <x-ui.card title="Tautkan acara kalender">
                    @if ($events === [])
                        <p class="text-sm text-slate-500">Tidak ada acara yang dapat ditautkan (atau integrasi kalender belum aktif).</p>
                    @endif
                    <form method="POST" action="{{ route('activities.event', $activity->id) }}" class="flex flex-wrap items-end gap-2">@csrf @method('PUT')
                        <x-ui.select name="event_id" label="Acara" placeholder="— lepas tautan —" :options="collect($events)->mapWithKeys(fn ($e) => [$e->id => $e->title.' ('.$e->startsAt->format('d M Y').')'])->all()" :value="$activity->event_id" />
                        <x-ui.button variant="secondary">Simpan</x-ui.button>
                    </form>
                </x-ui.card>

                <x-ui.card title="Tautkan media">
                    <form method="POST" action="{{ route('activities.media.store', $activity->id) }}" class="flex flex-wrap items-end gap-2">@csrf
                        <x-ui.select name="asset_id" label="Media belum bertaut" :options="$attachable->pluck('original_name', 'id')->all()" />
                        <x-ui.button variant="secondary">Tautkan</x-ui.button>
                    </form>
                    @if ($media !== [])
                        <ul class="mt-2 space-y-1 text-xs">
                            @foreach ($media as $m)
                                <li class="flex items-center justify-between gap-2"><span class="truncate">{{ $m->original_name }}</span>
                                    <form method="POST" action="{{ route('activities.media.destroy', [$activity->id, $m->id]) }}">@csrf @method('DELETE')<button class="text-red-600 hover:underline">Lepas</button></form></li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>

                <x-ui.card title="Tempat">
                    <form method="POST" action="{{ route('activities.places.store', $activity->id) }}" class="space-y-2">@csrf
                        <x-ui.input name="name" label="Nama tempat" required />
                        <div class="grid grid-cols-2 gap-2">
                            <x-ui.input name="lat" label="Lintang" inputmode="decimal" />
                            <x-ui.input name="lng" label="Bujur" inputmode="decimal" />
                        </div>
                        <x-ui.button variant="secondary">Tambah tempat</x-ui.button>
                    </form>
                    @if ($activity->places->isNotEmpty())
                        <ul class="mt-2 space-y-1 text-xs">
                            @foreach ($activity->places as $p)
                                <li class="flex items-center justify-between gap-2"><span>{{ $p->name }}</span>
                                    <form method="POST" action="{{ route('activities.places.destroy', [$activity->id, $p->id]) }}">@csrf @method('DELETE')<button class="text-red-600 hover:underline">Hapus</button></form></li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>

                <x-ui.card title="Siaran langsung">
                    @if ($liveSecret)
                        <x-ui.alert type="warning">Simpan sekarang (tidak ditampilkan lagi): server {{ $liveSecret['url'] }} · kunci {{ $liveSecret['key'] }}</x-ui.alert>
                    @endif
                    @if (! $live)
                        <p class="text-sm text-slate-500">Integrasi belum aktif.</p>
                    @else
                        <form method="POST" action="{{ route('activities.live.start', $activity->id) }}" class="space-y-2">@csrf
                            <x-ui.input name="title" label="Judul siaran" :value="$activity->title" maxlength="100" required />
                            <x-ui.select name="privacy" label="Privasi" :options="['private' => 'Pribadi', 'unlisted' => 'Tidak terdaftar', 'public' => 'Publik']" value="private" />
                            <x-ui.button variant="secondary">Buat siaran</x-ui.button>
                        </form>
                    @endif
                    <ul class="mt-2 space-y-1 text-xs">
                        @foreach ($activity->externalLinks->where('provider', 'youtube_live') as $l)
                            <li>@if ($l->safeUrl())<a href="{{ $l->safeUrl() }}" target="_blank" rel="noopener noreferrer" class="text-brand-700 hover:underline">{{ $l->title ?: 'Tonton' }}</a>@else{{ $l->title }}@endif
                                <x-ui.badge>{{ $l->status }}</x-ui.badge>
                                @if ($l->status === 'live')
                                    <form method="POST" action="{{ route('activities.live.end', [$activity->id, $l->id]) }}" class="inline">@csrf<button class="text-red-600 hover:underline">Akhiri</button></form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endif
        </div>
    </div>
</x-layouts.app>
