<x-ui.card title="Akses darurat">
    <p class="text-sm text-slate-700">
        <span class="font-semibold">{{ $count }}</span> permintaan akses darurat menunggu keputusan Anda.
        <a href="{{ route('legacy.index') }}" class="text-brand-700 hover:underline">Tinjau</a>
    </p>
</x-ui.card>
