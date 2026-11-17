<x-layouts.app title="Buat rumah tangga">
    <x-ui.card>
        <form method="POST" action="{{ route('households.store') }}" class="grid gap-4 md:grid-cols-2"
              x-data="{ country: @js(old('country_code', 'ID')) }">
            @csrf
            <x-ui.input name="name" label="Nama rumah tangga" required class="md:col-span-2" placeholder="Keluarga Bahri" />
            <x-ui.textarea name="description" label="Deskripsi" class="md:col-span-2" />

            <x-ui.select name="country_code" label="Negara" value="ID" required :options="$countries" x-model="country" />
            <x-ui.textarea name="address" label="Alamat utama (opsional)" help="Jalan, nomor, RT/RW." />

            <div class="contents" x-show="country === 'ID'" x-cloak>
                @include('reference::partials.region-picker')
            </div>
            <div class="contents" x-show="country !== 'ID'" x-cloak>
                <x-ui.input name="state" label="Provinsi / negara bagian" />
                <x-ui.input name="regional" label="Kota / kabupaten" />
            </div>
            <x-ui.input name="postal_code" label="Kode pos" inputmode="numeric" autocomplete="postal-code" />

            <x-ui.select name="base_currency" label="Mata uang dasar" value="IDR" required :options="$currencies"
                         help="Tidak bisa diubah setelah ada transaksi." />
            @include('reference::partials.timezone-select', ['name' => 'timezone', 'label' => 'Zona waktu', 'value' => 'Asia/Jakarta', 'required' => true])
            <div class="md:col-span-2"><x-ui.button>Buat rumah tangga</x-ui.button></div>
        </form>
    </x-ui.card>
</x-layouts.app>
