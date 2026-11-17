<x-layouts.app title="Catatan rahasia">
    @include('communication::partials.tabs')

    <x-ui.alert type="info">Catatan terenkripsi dan hanya dapat dibuka pemiliknya. Pemilik/admin rumah tangga tidak otomatis dapat membukanya. Jangan menyimpan kata sandi atau PIN bank pada catatan.</x-ui.alert>

    <x-ui.card title="Catatan saya">
        <x-slot:actions>
            <a href="{{ route('notes.create') }}" class="rounded-lg bg-brand-600 px-3 py-1.5 text-sm text-white hover:bg-brand-700">Catatan baru</a>
        </x-slot:actions>
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($own as $n)
                <li>
                    <a href="{{ route('notes.show', $n['id']) }}" class="flex items-center justify-between gap-3 py-3 hover:bg-slate-50">
                        <span class="min-w-0 truncate font-medium">{{ $n['locked'] ? 'Catatan terkunci' : $n['title'] }}</span>
                        <span class="flex shrink-0 items-center gap-2 text-xs text-slate-500">
                            @if ($n['pinned'])<x-ui.badge color="amber">disematkan</x-ui.badge>@endif
                            @if ($n['locked'])<x-ui.badge>passcode</x-ui.badge>@endif
                            @if ($n['classification'] === 'highly_sensitive')<x-ui.badge color="red">sangat sensitif</x-ui.badge>@endif
                            {{ $n['updated_at']?->diffForHumans() }}
                        </span>
                    </a>
                </li>
            @empty
                <li class="py-4 text-slate-500">Belum ada catatan.</li>
            @endforelse
        </ul>
    </x-ui.card>

    @if ($shared !== [])
        <x-ui.card title="Dibagikan kepada saya" subtitle="Akses sementara; dapat dicabut pemilik kapan saja.">
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($shared as $n)
                    <li>
                        <a href="{{ route('notes.show', $n['id']) }}" class="flex items-center justify-between py-3 hover:bg-slate-50">
                            <span class="truncate font-medium">{{ $n['title'] }}</span>
                            <span class="text-xs text-slate-500">{{ $n['updated_at']?->diffForHumans() }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif
</x-layouts.app>
