<x-layouts.app title="Wasiat">
    @include('legacy::partials.tabs')
    <x-ui.alert type="warning">Ini adalah catatan dan arsip digital, bukan wasiat yang sah secara hukum. Keabsahan, saksi, penandatanganan, dan pelaksanaan mengikuti hukum yurisdiksi Anda; konsultasikan dengan notaris atau penasihat hukum.</x-ui.alert>

    <x-ui.card title="Catatan wasiat">
        @if ($canCreate)
            <x-slot:actions>
                <a href="{{ route('will.create') }}" class="rounded-lg bg-brand-600 px-3 py-1.5 text-sm text-white hover:bg-brand-700">Buat catatan wasiat</a>
            </x-slot:actions>
        @endif
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($wills as $w)
                <li>
                    <a href="{{ route('will.show', $w['id']) }}" class="flex items-center justify-between gap-3 py-3 hover:bg-slate-50">
                        <span class="min-w-0 truncate font-medium">{{ $w['title'] }}</span>
                        <span class="flex shrink-0 items-center gap-2 text-xs text-slate-500">
                            <x-ui.badge :color="['draft' => 'slate', 'active' => 'green', 'revoked' => 'red'][$w['status']]">{{ ['draft' => 'draf', 'active' => 'aktif', 'revoked' => 'dicabut'][$w['status']] }}</x-ui.badge>
                            @unless ($w['mine'])<x-ui.badge color="amber">akses darurat</x-ui.badge>@endunless
                        </span>
                    </a>
                </li>
            @empty
                <li class="py-4 text-slate-500">Belum ada catatan wasiat.</li>
            @endforelse
        </ul>
    </x-ui.card>
</x-layouts.app>
