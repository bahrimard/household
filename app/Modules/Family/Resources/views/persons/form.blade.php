<x-layouts.app :title="$person->exists ? 'Ubah person' : 'Tambah person'">
    <x-ui.card>
        <form method="POST" action="{{ $person->exists ? route('family.persons.update', $person->id) : route('family.persons.store') }}" class="grid gap-4 md:grid-cols-2">
            @csrf
            @if ($person->exists) @method('PUT') @endif
            <x-ui.input name="full_name" label="Nama lengkap" :value="$person->full_name" required />
            <x-ui.input name="nickname" label="Nama panggilan" :value="$person->nickname" />
            <x-ui.select name="gender" label="Jenis kelamin" :value="$person->gender" placeholder="—"
                         :options="['male' => 'Laki-laki', 'female' => 'Perempuan', 'other' => 'Lainnya', 'undisclosed' => 'Tidak disebutkan']" />
            <x-ui.input name="birth_date" type="date" label="Tanggal lahir" :value="$person->birth_date?->format('Y-m-d')" />
            <x-ui.input name="death_date" type="date" label="Tanggal wafat (bila ada)" :value="$person->death_date?->format('Y-m-d')" />
            <x-ui.textarea name="notes" label="Catatan" :value="$person->notes" />
            @unless ($person->exists)
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="add_to_household" value="1"> Jadikan anggota rumah tangga aktif</label>
                <x-ui.select name="role_key" label="Peran (bila dijadikan anggota)" value="member" :options="['member' => 'Anggota', 'child' => 'Anak/Tanggungan', 'external' => 'Keluarga besar']" />
            @endunless
            <div class="md:col-span-2"><x-ui.button>Simpan</x-ui.button></div>
        </form>
    </x-ui.card>
</x-layouts.app>
