<x-layouts.app title="Dashboard" :subtitle="$household ? 'Ringkasan '.$household->name : null" :wide="true">
    @if (! $household)
        <x-ui.card>
            <div class="empty-state">
                <span class="stat-icon" aria-hidden="true"><x-ui.icon name="home" /></span>
                <h2 class="text-lg font-semibold text-zinc-950">Selamat datang</h2>
                <p class="max-w-md text-sm">Mulai dengan membuat rumah tangga Anda, atau terima undangan dari anggota keluarga.</p>
                <a href="{{ route('households.create') }}" class="btn btn-primary mt-2"><x-ui.icon name="plus" size="h-4 w-4" /> Buat rumah tangga</a>
            </div>
        </x-ui.card>
    @else
        <div class="grid gap-4 lg:grid-cols-3">
            <x-ui.card title="{{ $household->name }}" subtitle="Ringkasan rumah tangga" class="lg:col-span-1">
                <x-slot:actions>
                    <a href="{{ route('household.show') }}" class="btn btn-secondary btn-sm">Detail <x-ui.icon name="chevron-right" size="h-4 w-4" /></a>
                </x-slot:actions>
                <ul class="mb-4 flex flex-wrap gap-2" aria-label="Rincian">
                    <li class="chip"><x-ui.icon name="users" size="h-4 w-4" /> {{ count($members) }} anggota</li>
                    <li class="chip"><x-ui.icon name="wallet" size="h-4 w-4" /> {{ $household->baseCurrency }}</li>
                    <li class="chip"><x-ui.icon name="clock" size="h-4 w-4" /> {{ $household->timezone }}</li>
                </ul>
                <ul class="rows" aria-label="Anggota">
                    @foreach ($members as $m)
                        <li class="row" style="display:flex">
                            <div class="row-main">
                                <span class="avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($m->fullName, 0, 1)) }}</span>
                                <div>
                                    <a href="{{ route('family.persons.show', $m->id) }}" class="row-title link">{{ $m->fullName }}</a>
                                    @if ($m->isDeceased)<x-ui.badge>almarhum</x-ui.badge>@endif
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>
                <a href="{{ route('family.index') }}" class="btn btn-ghost mt-3 w-full">Lihat keluarga <x-ui.icon name="chevron-right" size="h-4 w-4" /></a>
            </x-ui.card>

            @foreach ($widgets as $html){!! $html !!}@endforeach
        </div>
    @endif
</x-layouts.app>
