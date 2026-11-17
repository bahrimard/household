<x-ui.card title="Obrolan">
    <p class="text-sm text-slate-700">
        Anda memiliki <span class="font-semibold">{{ $unread }}</span> pesan belum dibaca.
        <a href="{{ route('chat.index') }}" class="text-brand-700 hover:underline">Buka obrolan</a>
    </p>
</x-ui.card>
