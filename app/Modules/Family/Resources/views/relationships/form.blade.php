<x-layouts.app title="Tambah relasi">
    <x-ui.card>
        <p class="mb-4 text-sm text-slate-600">Baca sebagai: <em>[Person A] adalah [tipe] dari [Person B]</em>. Arah kebalikan (mis. “anak”) otomatis konsisten.</p>
        <form method="POST" action="{{ route('family.relationships.store') }}" class="grid gap-4 md:grid-cols-3">
            @csrf
            <x-ui.select name="from_person_id" label="Person A" :options="$people" :value="$from" placeholder="Pilih…" required />
            <div class="space-y-1">
                <label for="relationship_type_id" class="block text-sm font-medium text-slate-700">Tipe</label>
                <select id="relationship_type_id" name="relationship_type_id" class="block w-full rounded-lg border-slate-300 text-sm" required>
                    @foreach ($types as $t)<option value="{{ $t->id }}">{{ $t->label }}@if (! $t->is_symmetric) ↔ {{ $t->inverse_label }}@endif</option>@endforeach
                </select>
            </div>
            <x-ui.select name="to_person_id" label="Person B" :options="$people" placeholder="Pilih…" required />
            <x-ui.input name="start_date" type="date" label="Mulai (mis. tanggal menikah)" />
            <x-ui.input name="end_date" type="date" label="Berakhir (opsional)" />
            <x-ui.textarea name="notes" label="Catatan" rows="1" />
            <div class="md:col-span-3"><x-ui.button>Simpan relasi</x-ui.button></div>
        </form>
    </x-ui.card>
</x-layouts.app>
