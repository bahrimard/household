<x-layouts.guest title="Tidak ada akses">
    <p class="text-sm leading-relaxed text-zinc-600">
        Anda tidak punya izin untuk tindakan ini. Peran Anda mungkin baru saja berubah, atau halaman yang Anda buka sudah kedaluwarsa.
    </p>
    <div class="mt-6 flex flex-wrap gap-3">
        <a href="{{ url('/household') }}" class="btn btn-primary">Ke Rumah tangga</a>
        <a href="{{ url('/') }}" class="btn btn-secondary">Ke Dasbor</a>
    </div>
</x-layouts.guest>
