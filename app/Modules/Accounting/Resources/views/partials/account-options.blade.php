{{-- Opsi akun dikelompokkan per tipe. Variabel: $accounts (AccountView[]), $only (tipe yang ditampilkan, opsional), $selected --}}
@php
    $labels = ['asset' => 'Aset', 'liability' => 'Kewajiban', 'equity' => 'Ekuitas', 'income' => 'Pendapatan', 'expense' => 'Beban'];
    $only = $only ?? array_keys($labels);
    $selected = (string) ($selected ?? '');
@endphp
<option value="">— pilih akun —</option>
@foreach ($labels as $type => $label)
    @if (in_array($type, $only, true))
        <optgroup label="{{ $label }}">
            @foreach ($accounts as $a)
                @if ($a->type === $type)
                    <option value="{{ $a->id }}" @selected($selected === $a->id)>{{ $a->code }} {{ $a->name }}</option>
                @endif
            @endforeach
        </optgroup>
    @endif
@endforeach
