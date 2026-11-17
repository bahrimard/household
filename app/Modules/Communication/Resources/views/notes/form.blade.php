<x-layouts.app :title="$note ? 'Ubah catatan' : 'Catatan baru'">
    <x-ui.card>
        <form method="POST" action="{{ $note ? route('notes.update', $note->id) : route('notes.store') }}" class="space-y-4">
            @csrf
            @if ($note) @method('PUT') @endif
            <x-ui.input name="title" label="Judul" :value="$note?->title" maxlength="200" required />
            <x-ui.textarea name="body" label="Isi" :value="$note?->body" rows="10" />
            <x-ui.select name="classification" label="Klasifikasi" :value="$note?->classification ?? 'private'"
                         :options="['private' => 'Pribadi', 'highly_sensitive' => 'Sangat sensitif']" />
            <x-ui.input name="passcode" type="password" label="Passcode kedua (opsional)" autocomplete="new-password"
                        help="Minimal 6 karakter. Catatan berpasscode meminta passcode setiap dibuka." />
            @if ($note?->hasPasscode())
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="remove_passcode" value="1"> Hapus passcode</label>
            @endif
            @unless ($note)
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="personal" value="1"> Pribadi, tidak dikaitkan dengan rumah tangga aktif</label>
            @endunless
            <div class="flex gap-2">
                <x-ui.button>Simpan</x-ui.button>
                <a href="{{ $note ? route('notes.show', $note->id) : route('notes.index') }}" class="rounded-lg px-4 py-2 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Batal</a>
            </div>
        </form>
    </x-ui.card>
</x-layouts.app>
