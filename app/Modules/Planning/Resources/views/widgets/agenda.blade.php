<x-ui.card title="Agenda & notifikasi" class="lg:col-span-2">
    <x-slot:actions>
        <a href="{{ route('notifications.index') }}" class="inline-flex items-center gap-1 text-sm text-brand-700 hover:underline">Notifikasi
            @if ($unread > 0)<span class="rounded-full bg-red-600 px-2 py-0.5 text-xs font-medium text-white" aria-label="{{ $unread }} belum dibaca">{{ $unread }}</span>@endif
        </a>
    </x-slot:actions>
    @if ($canSeeCalendar)
        <ul class="space-y-1 text-sm">
            @forelse ($upcoming as $o)
                <li class="flex justify-between gap-2">
                    <a href="{{ route('calendar.events.show', $o['event']->id) }}" class="truncate hover:underline">{{ $o['event']->title }}</a>
                    <span class="shrink-0 text-slate-500">{{ \App\Modules\Planning\Application\TimeFormat::when($o['startsAt'], $tz, $o['event']->all_day, $o['event']->timezone) }}</span>
                </li>
            @empty
                <li class="text-slate-600">Tidak ada agenda 7 hari ke depan.</li>
            @endforelse
        </ul>
        <a href="{{ route('calendar.index') }}" class="mt-2 inline-block text-sm text-brand-700 hover:underline">Buka kalender</a>
    @endif
    @if ($recent->isNotEmpty())
        <ul class="mt-3 space-y-1 border-t border-slate-100 pt-2 text-sm">
            @foreach ($recent as $n)<li class="truncate">{{ $n->title }}</li>@endforeach
        </ul>
    @endif
</x-ui.card>
