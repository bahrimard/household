<x-layouts.app title="Periode akuntansi" :wide="true">
    @include('accounting::partials.nav')
    <x-ui.card subtitle="Periode tertutup menolak posting; periode terkunci bersifat permanen. Koreksi di periode tertutup dilakukan lewat jurnal pembalik pada periode berjalan.">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Periode</th><th scope="col">Rentang</th><th scope="col">Status</th>@if ($canClose)<th scope="col"></th>@endif</tr></thead>
                <tbody>
                    @forelse ($periods as $p)
                        <tr class="border-t border-slate-100">
                            <td class="py-2 font-medium">{{ $p->name }}</td>
                            <td>{{ \App\Shared\Support\Format::date($p->start_date) }} – {{ \App\Shared\Support\Format::date($p->end_date) }}</td>
                            <td><x-ui.badge :color="['open' => 'green', 'closed' => 'amber', 'locked' => 'red'][$p->status]">{{ ['open' => 'Terbuka', 'closed' => 'Ditutup', 'locked' => 'Terkunci'][$p->status] }}</x-ui.badge></td>
                            @if ($canClose)
                                <td class="flex flex-wrap justify-end gap-2 py-1">
                                    @if ($p->status === 'open')<form method="POST" action="{{ route('finance.periods.close', $p->id) }}">@csrf<x-ui.button variant="secondary">Tutup</x-ui.button></form>@endif
                                    @if ($p->status === 'closed')<form method="POST" action="{{ route('finance.periods.reopen', $p->id) }}">@csrf<x-ui.button variant="secondary">Buka kembali</x-ui.button></form>@endif
                                    @if ($p->status !== 'locked')<form method="POST" action="{{ route('finance.periods.lock', $p->id) }}" onsubmit="return confirm('Kunci permanen? Periode terkunci tidak dapat dibuka lagi.')">@csrf<x-ui.button variant="danger">Kunci</x-ui.button></form>@endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-6 text-center text-slate-500">Belum ada periode. Semua tanggal terbuka untuk posting.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-ui.card>
    @if ($canClose)
        <x-ui.card title="Buat periode">
            <form method="POST" action="{{ route('finance.periods.store') }}" class="grid gap-3 sm:grid-cols-4">
                @csrf
                <x-ui.input name="name" label="Nama" placeholder="mis. Maret 2026" maxlength="60" />
                <x-ui.input name="start_date" type="date" label="Mulai" required />
                <x-ui.input name="end_date" type="date" label="Selesai" required />
                <div class="flex items-end"><x-ui.button>Buat periode</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif
</x-layouts.app>
