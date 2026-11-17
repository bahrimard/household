{{--
    Pilihan zona waktu IANA dari data acuan. Parameter: $name, $label, $value, $required, $help.
    Indonesia (WIB/WITA/WIT) di kelompok pertama; sisanya urut identifier. Nilai tersimpan yang tak ada
    di daftar tetap ditampilkan agar tidak hilang diam-diam saat formulir disimpan.
--}}
@php
    $zones = app(\App\Modules\Reference\Contracts\ReferenceLookup::class)->timezones();
    $current = (string) old($name, $value ?? '');
    $indonesia = array_values(array_filter($zones, fn ($z) => $z->countryAlpha2 === 'ID'));
    $others = array_values(array_filter($zones, fn ($z) => $z->countryAlpha2 !== 'ID'));
    $known = array_map(fn ($z) => $z->identifier, $zones);
    $hasError = $errors->has($name);
    $describedBy = trim((($help ?? null) ? $name.'-help ' : '').($hasError ? $name.'-error' : ''));
@endphp
<div>
    <label for="{{ $name }}" class="field-label">{{ $label }}@if ($required ?? false)<span class="text-red-700" aria-hidden="true"> *</span>@endif</label>
    <select id="{{ $name }}" name="{{ $name }}"
            @if ($required ?? false) required @endif
            @if ($hasError) aria-invalid="true" @endif
            @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif>
        @if ($current !== '' && ! in_array($current, $known, true))
            <option value="{{ $current }}" selected>{{ $current }} (nilai tersimpan)</option>
        @endif
        <optgroup label="Indonesia">
            @foreach ($indonesia as $z)
                <option value="{{ $z->identifier }}" @selected($current === $z->identifier)>{{ $z->abbreviation }} · {{ $z->identifier }}@if ($z->comment) — {{ $z->comment }}@endif</option>
            @endforeach
        </optgroup>
        <optgroup label="Zona waktu lain">
            @foreach ($others as $z)
                <option value="{{ $z->identifier }}" @selected($current === $z->identifier)>{{ $z->identifier }}</option>
            @endforeach
        </optgroup>
    </select>
    @if ($help ?? null)<p id="{{ $name }}-help" class="field-help">{{ $help }}</p>@endif
    @error($name)<p id="{{ $name }}-error" class="field-error">{{ $message }}</p>@enderror
</div>
