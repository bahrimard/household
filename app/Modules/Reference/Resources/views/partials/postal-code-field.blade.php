{{--
    Isian kode pos yang ikut pemilih wilayah (pasangkan dengan reference::partials.region-picker di formulir yang sama).
    Parameter: $value (nilai awal), $name (bawaan postal_code). Perilaku lengkap: resources/js/postal-code-field.js.
--}}
@php
    $name = $name ?? 'postal_code';
    $uid = $name;
@endphp
<div x-data="postalCodeField({ endpoint: @js(route('reference.regions.postal-codes', ['code' => '__CODE__'])), value: @js((string) old($name, $value ?? '')) })"
     @region-village-changed.window="villageChanged($event.detail.code)">
    <label for="{{ $uid }}" class="field-label">Kode pos</label>
    <input id="{{ $uid }}" name="{{ $name }}" type="text" inputmode="numeric" autocomplete="postal-code" maxlength="16"
           x-model="value" aria-describedby="{{ $uid }}-help {{ $errors->has($name) ? $uid.'-error' : '' }}"
           @if ($errors->has($name)) aria-invalid="true" @endif>
    <div x-show="options.length > 1" x-cloak class="mt-2">
        <label for="{{ $uid }}-choices" class="field-label">Pilihan kode pos kelurahan/desa ini</label>
        <select id="{{ $uid }}-choices" @change="choose($event)">
            <option value="">Pilih kode pos</option>
            <template x-for="o in options" :key="o"><option :value="o" x-text="o" :selected="o === value"></option></template>
        </select>
    </div>
    <p id="{{ $uid }}-help" class="field-help" x-text="status || 'Terisi otomatis bila kelurahan atau desa dipilih dan datanya ada; boleh diisi sendiri.'"></p>
    <p class="sr-only" role="status" aria-live="polite" x-text="status"></p>
    @error($name)<p id="{{ $uid }}-error" class="field-error">{{ $message }}</p>@enderror
</div>
