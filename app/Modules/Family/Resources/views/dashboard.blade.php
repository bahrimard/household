<x-layouts.app title="Dashboard" :wide="true">
    @if (! $household)
        <x-ui.card title="Selamat datang">
            <p class="mb-4 text-sm text-slate-600">Mulai dengan membuat rumah tangga Anda, atau terima undangan dari anggota keluarga.</p>
            <a href="{{ route('households.create') }}" class="inline-flex rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700">Buat rumah tangga</a>
        </x-ui.card>
    @else
        <div class="grid gap-4 lg:grid-cols-3">
            <x-ui.card title="{{ $household->name }}" subtitle="Ringkasan rumah tangga" class="lg:col-span-1">
                <dl class="grid grid-cols-2 gap-2 text-sm">
                    <dt class="text-slate-500">Mata uang</dt><dd>{{ $household->baseCurrency }}</dd>
                    <dt class="text-slate-500">Zona waktu</dt><dd>{{ $household->timezone }}</dd>
                    <dt class="text-slate-500">Anggota</dt><dd>{{ count($members) }}</dd>
                </dl>
                <ul class="mt-3 space-y-1 text-sm">
                    @foreach ($members as $m)<li>{{ $m->fullName }}@if ($m->isDeceased) <x-ui.badge>almarhum</x-ui.badge>@endif</li>@endforeach
                </ul>
            </x-ui.card>

            @foreach ($widgets as $html){!! $html !!}@endforeach
        </div>
    @endif
</x-layouts.app>
