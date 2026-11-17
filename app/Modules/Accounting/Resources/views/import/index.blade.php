<x-layouts.app title="Impor transaksi" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card title="Unggah berkas" subtitle="XLSX atau CSV (maks. 5 MB, baris pertama = judul kolom). Hasil impor berupa transaksi DRAF yang dapat Anda tinjau sebelum diposting.">
        <form method="POST" action="{{ route('finance.import.upload') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
            @csrf
            <div><label for="file" class="field-label">Berkas</label><input id="file" type="file" name="file" accept=".xlsx,.csv" required class="text-sm"></div>
            <x-ui.button>Unggah &amp; lanjut ke pemetaan</x-ui.button>
        </form>
    </x-ui.card>
    <x-ui.card title="Riwayat impor">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Waktu</th><th scope="col">Berkas</th><th scope="col">Status</th><th scope="col" class="text-right">Baris</th><th scope="col" class="text-right">Diimpor</th></tr></thead>
                <tbody>
                    @forelse ($batches as $b)
                        <tr class="border-t border-slate-100">
                            <td class="py-2 whitespace-nowrap">{{ \App\Shared\Support\Format::date($b->created_at, 'd M Y H:i') }}</td>
                            <td><a class="text-brand-700 hover:underline" href="{{ route('finance.import.show', $b->id) }}">{{ $b->filename }}</a></td>
                            <td><x-ui.badge :color="['uploaded' => 'slate', 'previewed' => 'blue', 'committed' => 'green', 'rolled_back' => 'red'][$b->status]">{{ ['uploaded' => 'Diunggah', 'previewed' => 'Pratinjau', 'committed' => 'Dikomit', 'rolled_back' => 'Di-rollback'][$b->status] }}</x-ui.badge></td>
                            <td class="text-right">{{ $b->total_rows }}</td><td class="text-right">{{ $b->committed_rows }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-6 text-center text-slate-500">Belum ada impor.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-ui.card>
</x-layouts.app>
