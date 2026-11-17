<x-layouts.app :title="'Laporan: '.$activity->title">
    <div class="flex gap-2">
        <a href="{{ route('activities.report.pdf', $activity->id) }}" class="inline-flex items-center rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700">Unduh PDF</a>
        <a href="{{ route('activities.show', $activity->id) }}" class="inline-flex items-center rounded-lg px-4 py-2 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Kembali</a>
    </div>
    <x-ui.card>@include('media::activities._body')</x-ui.card>
</x-layouts.app>
