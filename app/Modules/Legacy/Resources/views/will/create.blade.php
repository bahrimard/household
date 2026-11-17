<x-layouts.app title="Buat catatan wasiat">
    <x-ui.alert type="warning">Catatan ini bukan wasiat yang sah secara hukum. Setiap versi disegel dan tidak dapat diubah; perubahan dibuat sebagai versi baru.</x-ui.alert>
    <x-ui.card>
        <form method="POST" action="{{ route('will.store') }}" class="space-y-4">
            @csrf
            <x-ui.input name="title" label="Judul" maxlength="200" required />
            @include('legacy::will._fields', ['documents' => $documents])
            <div class="space-y-2 text-sm">
                <label class="flex items-center gap-2"><input type="checkbox" name="legacy_shareable" value="1"> Sertakan dalam arsip warisan (dapat dibuka kontak darurat setelah disetujui dan wasiat aktif)</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="personal" value="1"> Pribadi, tidak dikaitkan dengan rumah tangga aktif</label>
            </div>
            <x-ui.button>Simpan sebagai draf</x-ui.button>
        </form>
    </x-ui.card>
</x-layouts.app>
