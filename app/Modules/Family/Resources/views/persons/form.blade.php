<x-layouts.app :title="$person->exists ? 'Ubah data orang' : 'Tambah orang'" :subtitle="$person->exists ? $person->full_name : null"
                :back="$person->exists ? route('family.persons.show', $person->id) : route('family.index')" :back-label="$person->exists ? 'Profil' : 'Keluarga'">
    <x-ui.card>
        <form method="POST" action="{{ $person->exists ? route('family.persons.update', $person->id) : route('family.persons.store') }}" class="grid gap-6">
            @csrf
            @if ($person->exists) @method('PUT') @endif

            <section class="form-section" aria-labelledby="sec-identitas">
                <h3 id="sec-identitas">Identitas</h3>
                <div class="form-grid">
                    <x-ui.input name="full_name" label="Nama lengkap" :value="$person->full_name" required />
                    <x-ui.input name="nickname" label="Nama panggilan" :value="$person->nickname" />
                    <x-ui.select name="gender" label="Jenis kelamin" :value="$person->gender" placeholder="—"
                                 :options="app(\App\Modules\Reference\Contracts\ReferenceLookup::class)->valueOptions('gender')" />
                </div>
            </section>

            <section class="form-section" aria-labelledby="sec-tanggal">
                <h3 id="sec-tanggal">Tanggal penting</h3>
                <div class="form-grid">
                    <x-ui.input name="birth_date" type="date" label="Tanggal lahir" :value="$person->birth_date?->format('Y-m-d')" />
                    <x-ui.input name="death_date" type="date" label="Tanggal wafat (bila ada)" :value="$person->death_date?->format('Y-m-d')" />
                </div>
            </section>

            <section class="form-section" aria-labelledby="sec-lain">
                <h3 id="sec-lain">Lainnya</h3>
                <div class="form-grid">
                    <x-ui.textarea name="notes" label="Catatan" :value="$person->notes" wrap="span-all" />
                    @unless ($person->exists)
                        <label class="span-all flex items-center gap-3 text-sm"><input type="checkbox" name="add_to_household" value="1" @checked(old('add_to_household'))> Jadikan anggota rumah tangga aktif</label>
                        <x-ui.select name="role_key" label="Peran (bila dijadikan anggota)" value="member" :options="['member' => 'Anggota', 'child' => 'Anak/Tanggungan', 'external' => 'Keluarga besar']" />
                    @endunless
                </div>
            </section>

            <div class="flex flex-wrap gap-3">
                <x-ui.button><x-ui.icon name="check" size="h-4 w-4" /> Simpan</x-ui.button>
                <a href="{{ $person->exists ? route('family.persons.show', $person->id) : route('family.index') }}" class="btn btn-secondary">Batal</a>
            </div>
        </form>
    </x-ui.card>
</x-layouts.app>
