<x-layouts.app title="Buat rumah tangga">
    <x-ui.card title="Data rumah tangga" subtitle="Isi yang utama dulu. Alamat dan wilayah boleh dilengkapi nanti di Pengaturan.">
        <form method="POST" action="{{ route('households.store') }}" class="grid gap-6"
              x-data="{ country: @js(old('country_code', 'ID')) }">
            @csrf

            <section class="form-section" aria-labelledby="sec-umum">
                <h3 id="sec-umum">Umum</h3>
                <div class="form-grid">
                    <x-ui.input name="name" label="Nama rumah tangga" required wrap="span-all" placeholder="Keluarga Bahri" />
                    <x-ui.textarea name="description" label="Deskripsi" wrap="span-all" />
                    <x-ui.select name="base_currency" label="Mata uang dasar" value="IDR" required :options="$currencies"
                                 help="Tidak bisa diubah setelah ada transaksi." />
                    @include('reference::partials.timezone-select', ['name' => 'timezone', 'label' => 'Zona waktu', 'value' => 'Asia/Jakarta', 'required' => true])
                </div>
            </section>

            <section class="form-section" aria-labelledby="sec-alamat">
                <h3 id="sec-alamat">Alamat utama (opsional)</h3>
                <div class="form-grid">
                    <x-ui.select name="country_code" label="Negara" value="ID" required :options="$countries" x-model="country" />
                    <x-ui.input name="postal_code" label="Kode pos" inputmode="numeric" autocomplete="postal-code" />
                    <x-ui.textarea name="address" label="Alamat" help="Jalan, nomor, RT/RW." wrap="span-all" />

                    <div class="contents" x-show="country === 'ID'" x-cloak>
                        @include('reference::partials.region-picker')
                    </div>
                    <div class="contents" x-show="country !== 'ID'" x-cloak>
                        <x-ui.input name="state" label="Provinsi / negara bagian" />
                        <x-ui.input name="regional" label="Kota / kabupaten" />
                    </div>
                </div>
            </section>

            <div><x-ui.button>Buat rumah tangga</x-ui.button></div>
        </form>
    </x-ui.card>
</x-layouts.app>
