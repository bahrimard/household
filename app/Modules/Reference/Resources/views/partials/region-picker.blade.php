{{--
    Pemilih wilayah bertingkat. Parameter:
      $value    array{province?: ?string, regency?: ?string, district?: ?string, village?: ?string} nilai awal
      $names    nama field formulir (bawaan province_code, regency_code, district_code, village_code)
      $required apakah wajib diisi sampai tingkat tertentu (bawaan: tidak)
    Nilai lama (old()) dari validasi yang gagal diutamakan.
--}}
@php
    $names = ($names ?? []) + ['province' => 'province_code', 'regency' => 'regency_code', 'district' => 'district_code', 'village' => 'village_code'];
    $value = $value ?? [];
    $initial = [];
    foreach (['province', 'regency', 'district', 'village'] as $level) {
        $initial[$level] = old($names[$level], $value[$level] ?? '') ?? '';
    }
    $uid = 'region-'.substr(md5(json_encode($names)), 0, 6);
    $levels = [
        'province' => ['Provinsi', 'Pilih provinsi'],
        'regency' => ['Kabupaten/Kota', 'Pilih kabupaten atau kota'],
        'district' => ['Kecamatan', 'Pilih kecamatan'],
        'village' => ['Kelurahan/Desa', 'Pilih kelurahan atau desa'],
    ];
@endphp
<fieldset class="span-all grid gap-4 md:grid-cols-2"
          x-data="regionPicker({ endpoint: @js(route('reference.regions.index')), province: @js($initial['province']), regency: @js($initial['regency']), district: @js($initial['district']), village: @js($initial['village']) })"
          @postal-code-matches.window="applyPostal($event.detail)">
    <legend class="field-label md:col-span-2">Wilayah (alamat di Indonesia)</legend>
    <p class="field-help md:col-span-2" x-show="matches" x-cloak>Pilihan dibatasi pada kelurahan atau desa dengan kode pos <strong x-text="postal"></strong>. <button type="button" class="link" @click="releaseFilter()">Tampilkan semua wilayah</button></p>

    <div class="md:col-span-2">
        <label for="{{ $uid }}-search" class="field-label">Cari wilayah</label>
        <input id="{{ $uid }}-search" type="search" autocomplete="off" x-model="query" @input="scheduleSearch()" @keydown.escape="clearSearch()"
               aria-describedby="{{ $uid }}-search-help" placeholder="Ketik nama kelurahan, kecamatan, atau kota">
        <p id="{{ $uid }}-search-help" class="field-help">Ketik minimal dua huruf, lalu pilih hasilnya; keempat daftar di bawah terisi otomatis. Boleh juga memilih manual.</p>
        <ul class="mt-2 divide-y divide-zinc-100 rounded-lg border border-zinc-200 bg-white" x-show="results.length > 0" x-cloak aria-label="Hasil pencarian wilayah">
            <template x-for="item in results" :key="item.code">
                <li>
                    <button type="button" class="block w-full px-3 py-2.5 text-left text-sm hover:bg-zinc-50 focus-visible:bg-zinc-50" @click="pick(item)">
                        <span class="font-medium text-zinc-900" x-text="item.name"></span>
                        <span class="block text-xs text-zinc-600" x-text="item.label"></span>
                    </button>
                </li>
            </template>
        </ul>
        <p class="mt-2 text-sm text-zinc-600" x-show="searched && results.length === 0" x-cloak>Tidak ada wilayah yang cocok. Coba kata lain atau pilih manual.</p>
    </div>

    @foreach ($levels as $level => [$label, $placeholder])
        <div>
            <label for="{{ $names[$level] }}" class="field-label">{{ $label }}@if (($required ?? false) && $level === 'province')<span class="text-red-700" aria-hidden="true"> *</span>@endif</label>
            <select id="{{ $names[$level] }}" name="{{ $names[$level] }}" x-ref="{{ $level }}"
                    x-model="{{ $level }}" @change="changed('{{ $level }}')"
                    :disabled="disabled('{{ $level }}')" :aria-busy="loading.{{ $level }} ? 'true' : 'false'"
                    @if ($errors->has($names[$level])) aria-invalid="true" aria-describedby="{{ $names[$level] }}-error" @endif
                    @if (($required ?? false) && $level === 'province') required @endif>
                <option value="">{{ $placeholder }}</option>
                <template x-for="o in lists.{{ $level }}" :key="o.code">
                    <option :value="o.code" x-text="o.name" :selected="o.code === {{ $level }}"></option>
                </template>
            </select>
            @if ($level !== 'province')
                <p class="field-help" x-show="disabled('{{ $level }}') && !loading.{{ $level }}" x-cloak>Pilih {{ strtolower(array_values($levels)[$loop->index - 1][0]) }} dulu.</p>
            @endif
            @error($names[$level])<p id="{{ $names[$level] }}-error" class="field-error">{{ $message }}</p>@enderror
        </div>
    @endforeach

    <p class="sr-only" role="status" aria-live="polite" x-text="status"></p>
    <p class="field-error md:col-span-2" role="alert" x-show="error" x-cloak x-text="error"></p>
</fieldset>
