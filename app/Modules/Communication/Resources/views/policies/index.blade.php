<x-layouts.app title="Obrolan anak">
    @include('communication::partials.tabs')

    <x-ui.card title="Kebijakan obrolan untuk anak" subtitle="Hanya wali anak atau pemilik rumah tangga yang dapat mengatur. Berlaku langsung di server.">
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($children as $child)
                <li class="py-3">
                    <form method="POST" action="{{ route('chat.policies.update', $child['person_id']) }}" class="flex flex-wrap items-end gap-3">
                        @csrf @method('PUT')
                        <span class="min-w-[8rem] font-medium">{{ $child['name'] }}</span>
                        <x-ui.select name="policy" label="Kebijakan" :value="$child['policy']->value" :options="$options" />
                        <x-ui.button>Simpan</x-ui.button>
                    </form>
                </li>
            @empty
                <li class="py-4 text-slate-500">Tidak ada anak yang dapat Anda atur pada rumah tangga ini.</li>
            @endforelse
        </ul>
        <p class="mt-3 text-xs text-slate-500">Diizinkan: anak boleh pada percakapan yang ia ikuti. Terbatas: hanya percakapan yang melibatkan wali (default). Dinonaktifkan: anak tidak dapat memakai obrolan.</p>
    </x-ui.card>
</x-layouts.app>
