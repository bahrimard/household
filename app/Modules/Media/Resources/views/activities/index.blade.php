<x-layouts.app title="Aktivitas" :wide="true">
    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
        <nav class="flex gap-2" aria-label="Filter status">
            <a href="{{ route('activities.index') }}" @class(['rounded-lg px-3 py-1.5 ring-1 ring-slate-300', 'bg-brand-600 text-white' => $status === null])>Semua</a>
            @foreach (\App\Modules\Media\Models\ActivityRecord::STATUSES as $key => $label)
                <a href="{{ route('activities.index', ['status' => $key]) }}" @class(['rounded-lg px-3 py-1.5 ring-1 ring-slate-300', 'bg-brand-600 text-white' => $status === $key])>{{ $label }}</a>
            @endforeach
        </nav>
        @if ($canManage)<a href="{{ route('activities.create') }}" class="rounded-lg bg-brand-600 px-3 py-1.5 font-medium text-white hover:bg-brand-700">+ Aktivitas</a>@endif
    </div>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($items as $a)
            <a href="{{ route('activities.show', $a->id) }}" class="block rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 hover:ring-brand-500">
                <p class="font-medium">{{ $a->title }}</p>
                <p class="text-sm text-slate-500">{{ \App\Modules\Media\Models\ActivityRecord::KINDS[$a->kind] ?? $a->kind }} · {{ $a->starts_on->translatedFormat('d M Y') }}@if ($a->ends_on) – {{ $a->ends_on->translatedFormat('d M Y') }}@endif</p>
                <p class="mt-1 text-xs text-slate-500"><x-ui.badge>{{ \App\Modules\Media\Models\ActivityRecord::STATUSES[$a->status] ?? $a->status }}</x-ui.badge> {{ $a->media_count }} media</p>
            </a>
        @empty
            <x-ui.card><p class="text-sm text-slate-500">Belum ada aktivitas.</p></x-ui.card>
        @endforelse
    </div>
    <div>{{ $items->links() }}</div>
</x-layouts.app>
