{{-- Baris pohon akun untuk laporan. Variabel: $rows (TreeRow[]), $currency --}}
@foreach ($rows as $r)
    <tr class="border-t border-slate-100">
        <td class="py-1.5" style="padding-left: {{ $r['depth'] * 1.25 }}rem">
            <a class="hover:underline {{ $r['has_children'] ? 'font-semibold' : '' }}" href="{{ route('finance.accounts.show', $r['id']) }}">{{ $r['code'] }} {{ $r['name'] }}</a>
        </td>
        <td class="text-right"><x-ui.money :amount="$r['total']" :currency="$currency" :signed="true" /></td>
    </tr>
@endforeach
