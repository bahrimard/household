@php
    $fmt = fn ($at) => \App\Modules\Planning\Application\TimeFormat::when($at, $tz, $event->all_day, $event->timezone);
    $statusLabel = ['scheduled' => 'Terjadwal', 'cancelled' => 'Dibatalkan', 'completed' => 'Selesai'][$event->status] ?? $event->status;
@endphp
<x-layouts.app :title="$event->title">
    <x-ui.card :subtitle="$calendar?->name">
        <dl class="grid gap-2 text-sm sm:grid-cols-2">
            <dt class="text-slate-500">Jenis</dt><dd>{{ ['event' => 'Acara', 'task' => 'Tugas', 'agenda' => 'Agenda'][$event->kind] }} <x-ui.badge>{{ $statusLabel }}</x-ui.badge></dd>
            <dt class="text-slate-500">Mulai</dt><dd>{{ $fmt($event->starts_at) }}</dd>
            @if ($event->ends_at)<dt class="text-slate-500">Selesai</dt><dd>{{ $event->all_day ? $fmt($event->ends_at->subDay()) : $fmt($event->ends_at) }}</dd>@endif
            @if ($event->location)<dt class="text-slate-500">Lokasi</dt><dd>{{ $event->location }}</dd>@endif
            @if ($event->category)<dt class="text-slate-500">Kategori</dt><dd>{{ $event->category }}</dd>@endif
            <dt class="text-slate-500">Prioritas</dt><dd>{{ ['low' => 'Rendah', 'normal' => 'Normal', 'high' => 'Tinggi'][$event->priority] }}</dd>
            @if ($responsible)<dt class="text-slate-500">Penanggung jawab</dt><dd>{{ $responsible }}</dd>@endif
            @if ($event->recurrence_rule)<dt class="text-slate-500">Pengulangan</dt><dd><code class="text-xs">{{ $event->recurrence_rule }}</code></dd>@endif
        </dl>
        @if ($event->description)<p class="mt-3 whitespace-pre-line text-sm text-slate-700">{{ $event->description }}</p>@endif

        <div class="mt-4 flex flex-wrap gap-2">
            @if ($canComplete)
                <form method="POST" action="{{ route('calendar.events.complete', $event->id) }}">@csrf
                    <input type="hidden" name="done" value="{{ $event->status === 'completed' ? 0 : 1 }}">
                    <x-ui.button variant="secondary">{{ $event->status === 'completed' ? 'Buka kembali tugas' : 'Tandai selesai' }}</x-ui.button>
                </form>
            @endif
            @if ($canManage)
                <a href="{{ route('calendar.events.edit', $event->id) }}" class="inline-flex items-center rounded-lg px-4 py-2 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Ubah</a>
                @if ($google)
                    <form method="POST" action="{{ route('calendar.events.google', $event->id) }}">@csrf<x-ui.button variant="secondary">Kirim ke Google Calendar</x-ui.button></form>
                @endif
                <form method="POST" action="{{ route('calendar.events.destroy', $event->id) }}" onsubmit="return confirm('Hapus item ini?')">@csrf @method('DELETE')<x-ui.button variant="danger">Hapus</x-ui.button></form>
            @endif
        </div>
    </x-ui.card>

    @if ($participants->isNotEmpty())
        <x-ui.card title="Peserta">
            <ul class="space-y-1 text-sm">
                @foreach ($participants as $p)
                    <li>{{ $names[$p->person_id]->fullName ?? 'Anggota' }}
                        <x-ui.badge :color="['accepted' => 'green', 'declined' => 'red', 'pending' => 'slate'][$p->rsvp]">{{ ['accepted' => 'Hadir', 'declined' => 'Tidak hadir', 'pending' => 'Menunggu'][$p->rsvp] }}</x-ui.badge></li>
                @endforeach
            </ul>
            @if ($myRsvp !== null)
                <form method="POST" action="{{ route('calendar.events.rsvp', $event->id) }}" class="mt-3 flex gap-2">@csrf
                    <button name="rsvp" value="accepted" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-sm text-white">Hadir</button>
                    <button name="rsvp" value="declined" class="rounded-lg bg-red-600 px-3 py-1.5 text-sm text-white">Tidak hadir</button>
                </form>
            @endif
        </x-ui.card>
    @endif

    @if ($event->recurrence_rule)
        <x-ui.card title="Kemunculan berikutnya">
            <ul class="space-y-1 text-sm">
                @foreach ($next as $o)
                    <li class="flex items-center justify-between gap-2"><span>{{ $fmt($o->startsAt) }}</span>
                        @if ($canManage)
                            <form method="POST" action="{{ route('calendar.events.exception', $event->id) }}">@csrf<input type="hidden" name="date" value="{{ $o->originalDate }}"><button class="text-xs text-red-600 hover:underline">Lewati kemunculan ini</button></form>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if (! empty($event->exception_dates))
                <p class="mt-2 text-xs text-slate-500">Dikecualikan: {{ implode(', ', $event->exception_dates) }}</p>
            @endif
        </x-ui.card>
    @endif

    <x-ui.card title="Pengingat saya">
        <ul class="space-y-1 text-sm">
            @forelse ($reminders as $r)
                <li class="flex items-center justify-between gap-2">
                    <span>{{ $r->offset_minutes }} menit sebelum · {{ $r->channel === 'email' ? 'email' : 'dalam aplikasi' }} · <x-ui.badge>{{ $r->status }}</x-ui.badge></span>
                    <form method="POST" action="{{ route('calendar.reminders.destroy', $r->id) }}">@csrf @method('DELETE')<button class="text-xs text-red-600 hover:underline">Hapus</button></form>
                </li>
            @empty
                <li class="text-slate-400">Belum ada pengingat.</li>
            @endforelse
        </ul>
        <form method="POST" action="{{ route('calendar.events.reminders.store', $event->id) }}" class="mt-3 grid gap-2 sm:grid-cols-3">@csrf
            <x-ui.select name="offset_minutes" label="Ingatkan" :options="[0 => 'Saat mulai', 10 => '10 menit sebelum', 60 => '1 jam sebelum', 1440 => '1 hari sebelum', 10080 => '1 minggu sebelum']" />
            <x-ui.select name="channel" label="Kanal" :options="['in_app' => 'Dalam aplikasi', 'email' => 'Email (bila diaktifkan)']" />
            <div class="flex items-end"><x-ui.button>Tambah pengingat</x-ui.button></div>
        </form>
    </x-ui.card>
    <a href="{{ route('calendar.index') }}" class="text-sm text-brand-700 hover:underline">&larr; Kembali ke kalender</a>
</x-layouts.app>
