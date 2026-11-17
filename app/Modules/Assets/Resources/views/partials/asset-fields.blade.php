{{-- Kolom bersama formulir akuisisi dan pendaftaran. Variabel: $categories, $conditions, $methods, $members, $prefix (id unik) --}}
<div class="grid gap-3 sm:grid-cols-2">
    <x-ui.input :name="$prefix.'name'" label="Nama aset" maxlength="150" required />
    <div class="space-y-1">
        <label for="{{ $prefix }}category_id" class="block text-sm font-medium text-slate-700">Kategori</label>
        <select id="{{ $prefix }}category_id" name="category_id" required class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
            <option value="">Pilih kategori</option>
            @foreach ($categories as $c)
                <option value="{{ $c->id }}" @selected(old('category_id') === $c->id)>{{ $c->name }}@if (! $c->is_depreciable) (tidak disusutkan)@endif</option>
            @endforeach
        </select>
        @error('category_id')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
    </div>
    <div class="space-y-1">
        <label for="{{ $prefix }}condition" class="block text-sm font-medium text-slate-700">Kondisi</label>
        <select id="{{ $prefix }}condition" name="condition" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">@foreach ($conditions as $v => $l)<option value="{{ $v }}" @selected(old('condition', 'good') === $v)>{{ $l }}</option>@endforeach</select>
    </div>
    <x-ui.input :name="$prefix.'serial_number'" label="Nomor seri" maxlength="100" />
    <x-ui.input :name="$prefix.'location'" label="Lokasi" maxlength="150" />
    <x-ui.input :name="$prefix.'warranty_until'" type="date" label="Garansi sampai" />
    <div class="sm:col-span-2"><x-ui.textarea :name="$prefix.'description'" label="Deskripsi" :rows="2" /></div>
</div>

<fieldset class="mt-4 rounded-lg border border-slate-200 p-3">
    <legend class="px-1 text-sm font-medium text-slate-700">Penyusutan (kosongkan untuk memakai bawaan kategori)</legend>
    <div class="grid gap-3 sm:grid-cols-3">
        <x-ui.input :name="$prefix.'useful_life_months'" type="number" label="Umur manfaat (bulan)" min="1" max="1200" />
        <x-ui.input :name="$prefix.'salvage_value'" label="Nilai residu" inputmode="decimal" help="Bawaan: persen residu kategori dari biaya." />
        <div class="space-y-1">
            <label for="{{ $prefix }}depreciation_method" class="block text-sm font-medium text-slate-700">Metode</label>
            <select id="{{ $prefix }}depreciation_method" name="depreciation_method" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm"><option value="">Bawaan kategori</option>@foreach ($methods as $v => $l)<option value="{{ $v }}" @selected(old('depreciation_method') === $v)>{{ $l }}</option>@endforeach</select>
        </div>
        <x-ui.input :name="$prefix.'declining_factor'" label="Faktor saldo menurun" inputmode="decimal" help="Hanya untuk metode saldo menurun (bawaan 1,5)." />
        <x-ui.input :name="$prefix.'depreciation_start'" type="date" label="Mulai disusutkan" help="Bawaan: tanggal perolehan." />
    </div>
</fieldset>

<fieldset class="mt-4 rounded-lg border border-slate-200 p-3">
    <legend class="px-1 text-sm font-medium text-slate-700">Kepemilikan (opsional)</legend>
    <p class="mb-2 text-xs text-slate-500">Kosongkan semua untuk aset milik bersama rumah tangga. Bila diisi, total harus tepat 100%. Keanggotaan rumah tangga tidak otomatis berarti kepemilikan.</p>
    <div class="grid gap-2 sm:grid-cols-2">
        @foreach ($members as $m)
            <div class="flex items-center gap-2">
                <label for="{{ $prefix }}owner_{{ $m->id }}" class="min-w-0 flex-1 truncate text-sm">{{ $m->fullName }}</label>
                <input id="{{ $prefix }}owner_{{ $m->id }}" name="owner_percent[{{ $m->id }}]" inputmode="decimal" placeholder="%" value="{{ old('owner_percent.'.$m->id) }}" class="w-24 rounded-lg border-slate-300 text-sm">
            </div>
        @endforeach
    </div>
    <div class="mt-3 space-y-1">
        <label for="{{ $prefix }}classification" class="block text-sm font-medium text-slate-700">Visibilitas</label>
        <select id="{{ $prefix }}classification" name="classification" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm sm:w-72"><option value="shared">Dibagikan ke anggota rumah tangga</option><option value="private" @selected(old('classification') === 'private')>Privat (hanya pemilik; wajib isi pemilik)</option></select>
    </div>
</fieldset>
<div class="mt-3"><x-ui.textarea :name="$prefix.'notes'" label="Catatan" :rows="2" /></div>
