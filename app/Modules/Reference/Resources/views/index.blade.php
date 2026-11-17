<x-layouts.app title="Data referensi">
    <div class="space-y-6">
        <x-ui.alert type="info">
            Data acuan ini global dan hanya-baca. Dataset resmi diperbarui oleh pengelola sistem lewat perintah operasi, bukan dari halaman ini.
            Tiap dataset mencatat sumber, versi, lisensi, dan status verifikasinya.
        </x-ui.alert>

        <x-ui.card title="Telusuri wilayah" subtitle="Provinsi sampai kelurahan/desa menurut kode wilayah Kemendagri.">
            <div class="grid gap-4 md:grid-cols-2">
                @include('reference::partials.region-picker', ['names' => ['province' => 'browse_province', 'regency' => 'browse_regency', 'district' => 'browse_district', 'village' => 'browse_village']])
            </div>
        </x-ui.card>

        <x-ui.card title="Katalog dataset">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[40rem] text-left text-sm">
                    <caption class="sr-only">Daftar dataset acuan beserta sumber, versi, jumlah baris, dan status verifikasi</caption>
                    <thead>
                        <tr class="border-b border-zinc-200 text-xs uppercase tracking-wide text-zinc-600">
                            <th scope="col" class="py-2 pr-4 font-semibold">Dataset</th>
                            <th scope="col" class="py-2 pr-4 font-semibold">Sumber dan lisensi</th>
                            <th scope="col" class="py-2 pr-4 text-right font-semibold">Baris</th>
                            <th scope="col" class="py-2 font-semibold">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 align-top">
                        @foreach ($datasets as $d)
                            <tr>
                                <th scope="row" class="py-3 pr-4 font-medium text-zinc-900">
                                    {{ $d->name }}
                                    <span class="mt-0.5 block text-xs font-normal text-zinc-600">{{ $d->description }}</span>
                                </th>
                                <td class="py-3 pr-4 text-zinc-700">
                                    <a href="{{ $d->sourceUrl }}" class="text-indigo-700 underline underline-offset-2" rel="noopener noreferrer" target="_blank">{{ $d->sourceName }}</a>
                                    <span class="mt-0.5 block text-xs text-zinc-600">Lisensi: {{ $d->license }} · Versi: {{ $d->version }}</span>
                                    @if ($d->notes)<span class="mt-0.5 block text-xs text-zinc-600">{{ $d->notes }}</span>@endif
                                </td>
                                <td class="py-3 pr-4 text-right tabular-nums">{{ number_format($d->rowCount, 0, ',', '.') }}</td>
                                <td class="py-3">
                                    @php($v = ['verified' => ['green', 'Terverifikasi'], 'secondary' => ['blue', 'Sumber sekunder'], 'unverified' => ['amber', 'Belum diverifikasi']][$d->verification] ?? ['slate', $d->verification])
                                    <x-ui.badge :color="$v[0]">{{ $v[1] }}</x-ui.badge>
                                    @if ($d->rowCount === 0)<span class="mt-1 block text-xs text-zinc-600">Belum dimuat</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.card>
    </div>
</x-layouts.app>
