@php
    $titleMap = ['month' => $date->translatedFormat('F Y'), 'week' => 'Minggu '.$gridStart->translatedFormat('d M').' – '.$gridEnd->subDay()->translatedFormat('d M Y'), 'list' => 'Agenda 30 hari'];
    $today = now($tz)->format('Y-m-d');
    $q = fn (array $extra = []) => route('calendar.index', $extra + ['view' => $view]);
    $itemLine = function (array $item) use ($tz) {
        $e = $item['event'];
        if ($e->all_day) { return 'Seharian'; }
        return $item['startsAt']->setTimezone($tz)->format('H:i');
    };
@endphp
<x-layouts.app title="Kalender" :wide="true">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2">
            <a href="{{ $q(['date' => $prev]) }}" class="btn btn-secondary" aria-label="Sebelumnya">&larr;</a>
            <a href="{{ $q(['date' => now($tz)->format('Y-m-d')]) }}" class="btn btn-secondary">Hari ini</a>
            <a href="{{ $q(['date' => $next]) }}" class="btn btn-secondary" aria-label="Berikutnya">&rarr;</a>
            <h2 class="ml-2 text-lg font-semibold">{{ $titleMap[$view] }}</h2>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <nav class="flex flex-wrap gap-2" aria-label="Tampilan kalender">
                @foreach (['month' => 'Bulan', 'week' => 'Minggu', 'list' => 'Agenda'] as $key => $label)
                    <a href="{{ route('calendar.index', ['view' => $key, 'date' => $date->format('Y-m-d')]) }}" class="tab" @if ($view === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <a href="{{ route('notifications.index') }}" class="btn btn-secondary">Notifikasi</a>
            @if ($canManage)
                <a href="{{ route('calendar.events.create', ['kind' => 'task']) }}" class="btn btn-secondary">+ Tugas</a>
                <a href="{{ route('calendar.events.create') }}" class="btn btn-primary">+ Acara</a>
            @endif
        </div>
    </div>

    <div class="grid gap-4 xl:grid-cols-4">
        <div class="min-w-0 xl:col-span-3">
            @if ($view === 'month')
                <div class="overflow-hidden rounded-2xl bg-white ring-1 ring-slate-200">
                    <div class="grid grid-cols-7 border-b border-slate-200 bg-slate-50 text-center text-xs font-medium text-slate-500">
                        @foreach (['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'] as $d)<div class="py-2">{{ $d }}</div>@endforeach
                    </div>
                    <div class="grid grid-cols-7">
                        @for ($day = $gridStart; $day->lessThan($gridEnd); $day = $day->addDay())
                            @php($key = $day->format('Y-m-d'))
                            @php($dayItems = $byDay[$key] ?? [])
                            <div @class(['min-h-16 min-w-0 border-b border-r border-slate-100 p-0.5 text-xs sm:min-h-24 sm:p-1', 'bg-slate-50 text-slate-600' => $day->month !== $date->month])>
                                <a href="{{ route('calendar.index', ['view' => 'week', 'date' => $key]) }}" @class(['inline-flex h-6 w-6 items-center justify-center rounded-full', 'bg-brand-600 text-white' => $key === $today]) @if ($key === $today) aria-current="date" @endif @if (count($dayItems) > 0) aria-label="{{ $day->day }}, {{ count($dayItems) }} acara" @endif>{{ $day->day }}</a>
                                {{-- Layar kecil: titik berwarna per acara (judul ada di tampilan minggu); sm ke atas: chip judul. --}}
                                @if (count($dayItems) > 0)
                                    <div class="mt-1 flex flex-wrap gap-0.5 sm:hidden" aria-hidden="true">
                                        @foreach (array_slice($dayItems, 0, 4) as $item)
                                            <span class="h-2 w-2 rounded-full {{ $item['done'] || $item['event']->status === 'cancelled' ? 'opacity-40' : '' }}" style="background-color: {{ $item['event']->calendar->color }}"></span>
                                        @endforeach
                                        @if (count($dayItems) > 4)<span class="text-[10px] leading-2 text-slate-500">+{{ count($dayItems) - 4 }}</span>@endif
                                    </div>
                                @endif
                                @foreach (array_slice($dayItems, 0, 3) as $item)
                                    <a href="{{ route('calendar.events.show', $item['event']->id) }}" class="mt-0.5 hidden truncate rounded px-1 py-0.5 text-white sm:block {{ $item['done'] || $item['event']->status === 'cancelled' ? 'line-through opacity-60' : '' }}" style="background-color: {{ $item['event']->calendar->color }}">{{ $item['event']->title }}</a>
                                @endforeach
                                @if (count($dayItems) > 3)
                                    <a href="{{ route('calendar.index', ['view' => 'week', 'date' => $key]) }}" class="mt-0.5 hidden text-slate-500 sm:block">+{{ count($dayItems) - 3 }} lagi</a>
                                @endif
                            </div>
                        @endfor
                    </div>
                </div>
                <p class="mt-2 text-xs text-slate-600 sm:hidden">Ketuk tanggal untuk melihat judul acaranya.</p>
            @else
                @php($days = $view === 'week' ? collect(range(0, 6))->map(fn ($i) => $gridStart->addDays($i)->format('Y-m-d'))->all() : array_keys($byDay))
                <div class="space-y-3">
                    @forelse ($days as $key)
                        @php($dayItems = $byDay[$key] ?? [])
                        @if ($view === 'week' || count($dayItems) > 0)
                            <x-ui.card :title="\Illuminate\Support\Carbon::parse($key)->translatedFormat('l, d F Y')" :subtitle="$key === $today ? 'Hari ini' : null">
                                @forelse ($dayItems as $item)
                                    @php($e = $item['event'])
                                    <div class="flex items-start gap-3 border-b border-slate-100 py-2 last:border-0">
                                        <span class="mt-1 h-3 w-3 shrink-0 rounded-full" style="background-color: {{ $e->calendar->color }}"></span>
                                        <div class="min-w-0 flex-1">
                                            <a href="{{ route('calendar.events.show', $e->id) }}" class="font-medium hover:underline {{ $item['done'] || $e->status === 'cancelled' ? 'line-through text-slate-600' : '' }}">{{ $e->title }}</a>
                                            @if ($e->kind === 'task')<x-ui.badge color="amber">Tugas</x-ui.badge>@endif
                                            @if ($e->recurrence_rule)<x-ui.badge color="blue">Berulang</x-ui.badge>@endif
                                            <p class="text-xs text-slate-500">{{ $itemLine($item) }}@if ($e->location) · {{ $e->location }}@endif · {{ $e->calendar->name }}</p>
                                        </div>
                                    </div>
                                @empty
                                    <p class="text-sm text-slate-600">Tidak ada acara.</p>
                                @endforelse
                            </x-ui.card>
                        @endif
                    @empty
                        <x-ui.card><p class="text-sm text-slate-500">Tidak ada acara dalam 30 hari ke depan.</p></x-ui.card>
                    @endforelse
                </div>
            @endif
            <p class="mt-2 text-xs text-slate-600">Waktu ditampilkan pada zona waktu {{ $tz }}. Halaman kalender tetap dapat dibuka tanpa koneksi (salinan terakhir).</p>
        </div>

        <aside class="space-y-4">
            <x-ui.card title="Kalender">
                <ul class="space-y-1 text-sm">
                    @foreach ($calendars as $c)
                        <li class="flex items-center justify-between gap-2">
                            <span class="flex items-center gap-2"><span class="h-3 w-3 rounded-full" style="background-color: {{ $c->color }}"></span>{{ $c->name }}
                                <x-ui.badge>{{ $c->owner_user_id ? 'pribadi' : 'keluarga' }}</x-ui.badge></span>
                            @if (! $c->is_default && $canManage && ($c->owner_user_id === auth()->id() || ($c->owner_user_id === null && $canAdmin)))
                                <form method="POST" action="{{ route('calendar.calendars.destroy', $c->id) }}" onsubmit="return confirm('Hapus kalender dan seluruh acaranya?')">@csrf @method('DELETE')
                                    <button class="text-xs text-red-700 hover:underline">Hapus</button></form>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @if ($canManage)
                    <form method="POST" action="{{ route('calendar.calendars.store') }}" class="mt-3 space-y-2 border-t border-slate-100 pt-3">@csrf
                        <x-ui.input name="name" label="Kalender baru" required maxlength="120" />
                        <div class="grid grid-cols-[1fr_auto] gap-3">
                            <x-ui.select name="scope" label="Jenis" :options="$canAdmin ? ['personal' => 'Pribadi', 'household' => 'Keluarga'] : ['personal' => 'Pribadi']" />
                            <x-ui.input name="color" type="color" label="Warna" value="#0f766e" />
                        </div>
                        <x-ui.button>Buat kalender</x-ui.button>
                    </form>
                @endif
            </x-ui.card>

            @if ($canManage)
                <x-ui.card title="Pengingat mandiri">
                    <form method="POST" action="{{ route('calendar.reminders.store') }}" class="space-y-2">@csrf
                        <x-ui.input name="title" label="Pengingat" required />
                        <x-ui.input name="remind_at" type="datetime-local" label="Waktu ({{ $tz }})" required />
                        <x-ui.select name="channel" label="Kanal" :options="['in_app' => 'Dalam aplikasi', 'email' => 'Email (bila diaktifkan)']" />
                        <x-ui.button>Tambah</x-ui.button>
                    </form>
                </x-ui.card>
            @endif

            <x-ui.card title="Google Calendar">
                @if (! $google['available'])
                    <p class="text-sm text-slate-500">Integrasi belum aktif.</p>
                @elseif (! $google['connected'])
                    <p class="text-sm text-slate-500">Akun Google Anda belum terhubung.</p>
                @else
                    <form method="POST" action="{{ route('calendar.google.pull') }}">@csrf<x-ui.button variant="secondary">Tarik acara Google</x-ui.button></form>
                    <form method="POST" action="{{ route('calendar.google.settings') }}" class="mt-2 flex items-center gap-2 text-sm">@csrf @method('PUT')
                        <label class="flex items-center gap-2"><input type="checkbox" name="auto" value="1" @checked($google['auto']) class="rounded"> Sinkron otomatis ke rumah tangga ini</label>
                        <x-ui.button variant="secondary">Simpan</x-ui.button>
                    </form>
                @endif
            </x-ui.card>
        </aside>
    </div>
</x-layouts.app>
