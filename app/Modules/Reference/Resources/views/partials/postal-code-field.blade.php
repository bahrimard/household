{{--
    Isian kode pos dua arah. Letakkan tepat setelah pilihan Negara dan SEBELUM reference::partials.region-picker di formulir
    yang sama. Parameter: $value (nilai awal), $name (bawaan postal_code), $country (ekspresi Alpine untuk kode negara
    terpilih, mis. 'country'; tanpa itu dianggap selalu Indonesia). Perilaku lengkap: resources/js/postal-code-field.js.
--}}
@php
    $name = $name ?? 'postal_code';
    $uid = $name;
    $country = $country ?? "'ID'";
@endphp
<div x-data="postalCodeField({ lookupEndpoint: @js(route('reference.postal-codes.villages', ['postal' => '__POSTAL__'])), villageEndpoint: @js(route('reference.regions.postal-codes', ['code' => '__CODE__'])), value: @js((string) old($name, $value ?? '')) })"
     x-effect="setActive({{ $country }})"
     @region-village-changed.window="villageChanged($event.detail.code)">
    <label for="{{ $uid }}" class="field-label">Kode pos</label>
    <input id="{{ $uid }}" name="{{ $name }}" type="text" inputmode="numeric" autocomplete="postal-code" maxlength="16"
           list="{{ $uid }}-list" placeholder="Ketik atau Pilih Kode Pos" enterkeyhint="next"
           x-model="value" @input="typed()" :aria-busy="loading ? 'true' : 'false'"
           aria-describedby="{{ $uid }}-help {{ $errors->has($name) ? $uid.'-error' : '' }}"
           @if ($errors->has($name)) aria-invalid="true" @endif>
    <datalist id="{{ $uid }}-list">
        <template x-for="o in options" :key="o"><option :value="o"></option></template>
    </datalist>
    <p id="{{ $uid }}-help" class="flex items-start gap-2" :class="kind === 'error' ? 'field-error' : 'field-help'">
        <svg x-show="loading" x-cloak class="spinner mt-0.5" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-opacity=".3" stroke-width="3"/>
            <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>
        </svg>
        <span x-text="status || 'Ketik 5 digit untuk mengisi wilayah otomatis, atau pilih wilayah dulu lalu pilih kode posnya. Boleh diisi sendiri.'"></span>
    </p>
    <p class="sr-only" role="status" aria-live="polite" x-text="kind === 'info' ? status : ''"></p>
    <p class="sr-only" role="alert" x-text="kind === 'error' ? status : ''"></p>
    @error($name)<p id="{{ $uid }}-error" class="field-error">{{ $message }}</p>@enderror
</div>
