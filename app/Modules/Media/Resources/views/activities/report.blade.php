<x-layouts.app :title="'Laporan: '.$activity->title">
    <div class="flex gap-2">
        <a href="{{ route('activities.report.pdf', $activity->id) }}" class="btn btn-primary">Unduh PDF</a>
        <a href="{{ route('activities.show', $activity->id) }}" class="btn btn-secondary">Kembali</a>
    </div>
    <x-ui.card>@include('media::activities._body')</x-ui.card>
</x-layouts.app>
