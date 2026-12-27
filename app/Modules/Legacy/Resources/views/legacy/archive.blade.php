<x-layouts.app title="Arsip warisan keluarga">
    @include('legacy::partials.tabs')
    <x-ui.alert type="info">Tampilan terkurasi dokumen dan wasiat yang ditandai sebagai arsip warisan. Jangan menyimpan kata sandi, PIN bank, atau rahasia autentikasi pada arsip.</x-ui.alert>

    @foreach ([['Milik saya', $mine], ['Dibagikan kepada saya', $shared]] as [$heading, $items])
        <x-ui.card :title="$heading">
            <ul class="divide-y divide-slate-100 text-sm">
                @forelse ($items as $item)
                    <li>
                        <a href="{{ $item['type'] === 'will' ? route('will.show', $item['id']) : route('documents.show', $item['id']) }}" class="flex items-center justify-between gap-3 py-3 hover:bg-slate-50">
                            <span class="min-w-0 truncate font-medium">{{ $item['title'] }}</span>
                            <span class="flex shrink-0 items-center gap-2 text-xs text-slate-500">
                                <x-ui.badge>{{ \App\Modules\Legacy\Application\DocumentService::CATEGORY_LABELS[$item['category']] ?? $item['category'] }}</x-ui.badge> {{ $item['owner'] }}
                            </span>
                        </a>
                    </li>
                @empty
                    <li class="py-3 text-slate-500">Belum ada.</li>
                @endforelse
            </ul>
        </x-ui.card>
    @endforeach

    @foreach ($grants as $g)
        <p class="text-xs text-slate-500">Akses darurat aktif sampai {{ $g->access_expires_at?->timezone(config('app.timezone'))->format('d M Y H:i') }}.</p>
    @endforeach
</x-layouts.app>
