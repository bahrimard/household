<x-layouts.app title="Unggah dokumen">
    <x-ui.card>
        <form method="POST" action="{{ route('documents.store') }}" enctype="multipart/form-data" class="grid gap-4 md:grid-cols-2">
            @csrf
            <x-ui.input name="title" label="Judul" maxlength="200" required />
            <x-ui.select name="category" label="Kategori" value="legal"
                         :options="['identity' => 'Identitas', 'legal' => 'Hukum', 'financial' => 'Keuangan', 'medical' => 'Medis', 'legacy' => 'Warisan', 'other' => 'Lainnya']" />
            <x-ui.select name="classification" label="Klasifikasi" value="highly_sensitive"
                         :options="['highly_sensitive' => 'Sangat sensitif (hanya saya)', 'private' => 'Pribadi (hanya saya)', 'restricted' => 'Terbatas (anggota berizin)', 'shared' => 'Bersama rumah tangga']" />
            <x-ui.input name="file" type="file" label="Berkas (PDF, JPG, PNG, WebP, TXT, DOCX; maks. 20 MB)" required />
            <x-ui.input name="change_note" label="Catatan versi (opsional)" maxlength="500" />
            <div class="space-y-2 text-sm">
                <label class="flex items-center gap-2"><input type="checkbox" name="legacy_shareable" value="1"> Sertakan dalam arsip warisan (dapat dibuka kontak darurat setelah disetujui)</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="personal" value="1"> Pribadi, tidak dikaitkan dengan rumah tangga aktif</label>
            </div>
            <div class="md:col-span-2"><x-ui.button>Unggah dan enkripsi</x-ui.button></div>
        </form>
    </x-ui.card>
</x-layouts.app>
