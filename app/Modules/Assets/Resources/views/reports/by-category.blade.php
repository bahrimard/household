<x-layouts.app title="Nilai aset per kategori" :wide="true">
    @include('assets::partials.nav')
    <x-ui.card :subtitle="'Aset aktif per '.\App\Shared\Support\Format::date($asOf)">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500"><th scope="col" class="py-2">Kategori</th><th scope="col" class="text-right">Jumlah</th><th scope="col" class="text-right">Biaya</th><th scope="col" class="text-right">Akumulasi</th><th scope="col" class="text-right">Nilai buku</th></tr></thead>
            <tbody>
                @forelse ($groups as $g)
                    <tr class="border-t border-slate-100"><td class="py-1.5">{{ $g['category'] }}</td><td class="text-right">{{ $g['count'] }}</td><td class="text-right"><x-ui.money :amount="$g['cost']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$g['accumulated']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$g['book_value']" :currency="$currency" /></td></tr>
                @empty
                    <tr><td colspan="5" class="py-6 text-center text-slate-500">Belum ada aset aktif.</td></tr>
                @endforelse
                <tr class="border-t-2 border-slate-300 font-semibold"><td class="py-1.5">Total</td><td class="text-right">{{ $summary['count'] }}</td><td class="text-right"><x-ui.money :amount="$summary['total_cost']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$summary['total_accumulated']" :currency="$currency" /></td><td class="text-right"><x-ui.money :amount="$summary['total_book_value']" :currency="$currency" /></td></tr>
            </tbody>
        </table>
    </x-ui.card>
</x-layouts.app>
