<x-layouts.app title="Pencarian">
    <form method="GET" action="{{ route('search.index') }}" role="search" class="flex gap-2">
        <div class="flex-1">
            <label for="q" class="sr-only">Kata kunci</label>
            <input id="q" name="q" type="search" value="{{ $query }}" maxlength="200" autofocus placeholder="Cari transaksi, aset, acara, dokumen…"
                   class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500">
        </div>
        <x-ui.button>Cari</x-ui.button>
    </form>

    @if ($query !== '' && mb_strlen($query) < $minLength)
        <x-ui.alert type="info">Masukkan minimal {{ $minLength }} karakter.</x-ui.alert>
    @endif

    @if ($failed > 0)
        <x-ui.alert type="warning">Sebagian sumber pencarian sedang bermasalah, sehingga hasil mungkin tidak lengkap.</x-ui.alert>
    @endif
    @if ($truncated)
        <x-ui.alert type="info">Pencarian dihentikan karena melewati batas waktu; persempit kata kunci untuk hasil lebih lengkap.</x-ui.alert>
    @endif

    @forelse ($groups as $type => $results)
        <x-ui.card :title="$type">
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($results as $result)
                    <li class="py-2">
                        <a href="{{ $result->url }}" class="font-medium text-brand-700 hover:underline">{{ $result->title }}</a>
                        @if ($result->subtitle)<span class="block text-slate-500">{{ $result->subtitle }}</span>@endif
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @empty
        @if (mb_strlen($query) >= $minLength && $failed === 0)
            <x-ui.card><p class="text-sm text-slate-500">Tidak ada hasil untuk "{{ $query }}".</p></x-ui.card>
        @endif
    @endforelse
</x-layouts.app>
