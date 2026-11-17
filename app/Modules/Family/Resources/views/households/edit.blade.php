<x-layouts.app title="Ubah data rumah tangga" subtitle="{{ $household->name }}" :back="route('household.show')" back-label="Rumah tangga">
    <x-ui.card>
    <form method="POST" action="{{ route('household.update') }}" class="grid gap-6"
          x-data="{ country: @js(old('country_code', $household->country_code)) }">
        @csrf @method('PUT')

        <section class="form-section" aria-labelledby="sec-umum">
            <h3 id="sec-umum">Umum</h3>
            <div class="form-grid">
                <x-ui.input name="name" label="Nama" :value="$household->name" required />
                @include('reference::partials.timezone-select', ['name' => 'timezone', 'label' => 'Zona waktu', 'value' => $household->timezone, 'required' => true])
                <x-ui.textarea name="description" label="Deskripsi" :value="$household->description" wrap="span-all" />
            </div>
        </section>

        <section class="form-section" aria-labelledby="sec-alamat">
            <h3 id="sec-alamat">Alamat</h3>
            <div class="form-grid">
                <x-ui.select name="country_code" label="Negara" :value="$household->country_code" required :options="$countries" x-model="country" />
                <x-ui.input name="postal_code" label="Kode pos" :value="$household->postal_code" inputmode="numeric" autocomplete="postal-code" />
                <x-ui.textarea name="address" label="Alamat" :value="$household->address" help="Jalan, nomor, RT/RW." wrap="span-all" />

                @if ($regionLabel)
                    <p class="form-note">Wilayah tersimpan: <strong>{{ $regionLabel }}</strong></p>
                @elseif ($household->country_code === 'ID' && ($household->state || $household->regional))
                    <p class="form-note">Tercatat sebelumnya sebagai teks: <strong>{{ collect([$household->regional, $household->state])->filter()->implode(', ') }}</strong>. Pilih wilayah di bawah agar alamat terstruktur.</p>
                @endif

                <div class="contents" x-show="country === 'ID'" x-cloak>
                    @include('reference::partials.region-picker', ['value' => ['province' => $household->province_code, 'regency' => $household->regency_code, 'district' => $household->district_code, 'village' => $household->village_code]])
                </div>
                <div class="contents" x-show="country !== 'ID'" x-cloak>
                    <x-ui.input name="state" label="Provinsi / negara bagian" :value="$household->state" />
                    <x-ui.input name="regional" label="Kota / kabupaten" :value="$household->regional" />
                </div>
            </div>
        </section>

        <p class="text-sm text-slate-600">Mata uang dasar: <strong>{{ $household->base_currency }}</strong> (tidak dapat diubah).</p>
        <div class="flex flex-wrap gap-3"><x-ui.button><x-ui.icon name="check" size="h-4 w-4" /> Simpan perubahan</x-ui.button><a href="{{ route('household.show') }}" class="btn btn-secondary">Batal</a></div>
    </form>
    </x-ui.card>
</x-layouts.app>
