<x-layouts.app title="Jadwal penyusutan" :wide="true">
    @include('assets::partials.nav')
    <x-ui.card :subtitle="count($table['rows']).' baris'">
        <x-slot:actions>
            @foreach (['xlsx' => 'XLSX', 'csv' => 'CSV'] as $f => $l)
                <a class="rounded-lg bg-white px-3 py-1.5 text-sm ring-1 ring-slate-300 hover:bg-slate-50" href="{{ route('assets.reports.schedule', ['format' => $f]) }}">Ekspor {{ $l }}</a>
            @endforeach
        </x-slot:actions>
        <div class="max-h-[32rem] overflow-auto">
            <table class="w-full text-sm">
                <thead class="sticky top-0 bg-white"><tr class="text-left text-slate-500">@foreach ($table['headers'] as $hd)<th class="py-2 pr-3">{{ $hd }}</th>@endforeach</tr></thead>
                <tbody>
                    @forelse (array_slice($table['rows'], 0, 500) as $row)
                        <tr class="border-t border-slate-100">@foreach ($row as $i => $cell)<td class="py-1 pr-3 {{ in_array($i, [4, 5, 6], true) ? 'text-right tabular-nums' : '' }}">{{ in_array($i, [4, 5, 6], true) ? \App\Shared\Support\Format::money((string) $cell, $currency) : $cell }}</td>@endforeach</tr>
                    @empty
                        <tr><td colspan="9" class="py-6 text-center text-slate-500">Belum ada jadwal penyusutan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if (count($table['rows']) > 500)<p class="mt-2 text-xs text-slate-500">Menampilkan 500 baris pertama; ekspor untuk data lengkap.</p>@endif
    </x-ui.card>
</x-layouts.app>
