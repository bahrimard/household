<x-layouts.app :title="$definition->name">
    <x-ui.card :title="$link->title" :subtitle="$link->module.' · '.$link->description">
        <dl class="grid gap-2 text-sm sm:grid-cols-2">
            <div><dt class="text-slate-500">Terlihat oleh</dt><dd>{{ $definition->visibility === 'household' ? 'Seluruh rumah tangga' : 'Hanya pembuat' }}</dd></div>
            <div><dt class="text-slate-500">Dibuat</dt><dd>{{ $definition->created_at->translatedFormat('d M Y') }}</dd></div>
        </dl>
        <h3 class="mt-4 text-sm font-semibold">Parameter</h3>
        @if (count($definition->parameters) === 0)
            <p class="text-sm text-slate-500">Tanpa parameter.</p>
        @else
            <ul class="mt-1 text-sm">
                @foreach ($definition->parameters as $key => $value)<li><code>{{ $key }}</code> = {{ $value }}</li>@endforeach
            </ul>
        @endif
        <div class="mt-4 flex gap-3">
            <a href="{{ $url }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700">Buka laporan</a>
            <a href="{{ route('reports.index') }}" class="rounded-lg bg-white px-4 py-2 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Kembali</a>
        </div>
    </x-ui.card>
</x-layouts.app>
