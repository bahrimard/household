<x-layouts.app title="Buat rumah tangga">
    <x-ui.card>
        <form method="POST" action="{{ route('households.store') }}" class="grid gap-4 md:grid-cols-2">
            @csrf
            <x-ui.input name="name" label="Nama rumah tangga" required class="md:col-span-2" placeholder="Keluarga Bahri" />
            <x-ui.textarea name="description" label="Deskripsi" class="md:col-span-2" />
            <x-ui.textarea name="address" label="Alamat utama (opsional)" />
            <div class="space-y-4">
                <x-ui.input name="regional" label="Kota/Kabupaten" />
                <x-ui.input name="postal_code" label="Kode pos" />
            </div>
            <x-ui.input name="state" label="Provinsi" />
            <x-ui.input name="country_code" label="Negara (ISO 2 huruf)" value="ID" required />
            <x-ui.input name="base_currency" label="Mata uang dasar (ISO 4217)" value="IDR" required
                        help="Tidak bisa diubah setelah ada transaksi." />
            <x-ui.input name="timezone" label="Zona waktu" value="Asia/Jakarta" required />
            <div class="md:col-span-2"><x-ui.button>Buat rumah tangga</x-ui.button></div>
        </form>
    </x-ui.card>
</x-layouts.app>
