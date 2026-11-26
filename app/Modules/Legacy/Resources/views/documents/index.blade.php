<x-layouts.app title="Dokumen">
    @include('legacy::partials.tabs')
    <x-ui.alert type="info">Dokumen dienkripsi di server dan setiap unduhan dicatat. Jangan menyimpan kata sandi atau PIN bank pada dokumen.</x-ui.alert>

    <x-ui.card title="Dokumen yang dapat Anda lihat">
        @if ($canUpload)
            <x-slot:actions>
                <a href="{{ route('documents.create') }}" class="btn btn-primary">Unggah dokumen</a>
            </x-slot:actions>
        @endif
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($documents as $d)
                <li>
                    <a href="{{ route('documents.show', $d['id']) }}" class="flex items-center justify-between gap-3 py-3 hover:bg-slate-50">
                        <span class="min-w-0 truncate font-medium">{{ $d['title'] }}</span>
                        <span class="flex shrink-0 items-center gap-2 text-xs text-slate-500">
                            <x-ui.badge>{{ \App\Modules\Legacy\Application\DocumentService::CATEGORY_LABELS[$d['category']] ?? $d['category'] }}</x-ui.badge>
                            @if ($d['classification'] === 'highly_sensitive')<x-ui.badge color="red">sangat sensitif</x-ui.badge>@endif
                            @if ($d['legacy'])<x-ui.badge color="blue">arsip warisan</x-ui.badge>@endif
                            @unless ($d['mine'])<x-ui.badge color="amber">dibagikan</x-ui.badge>@endunless
                        </span>
                    </a>
                </li>
            @empty
                <li class="py-4 text-slate-500">Belum ada dokumen.</li>
            @endforelse
        </ul>
    </x-ui.card>
</x-layouts.app>
