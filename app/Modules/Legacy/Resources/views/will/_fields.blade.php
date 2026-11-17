{{-- Kolom isi wasiat + penerima manfaat (dipakai pembuatan dan versi baru) --}}
<x-ui.textarea name="content" label="Isi catatan wasiat / instruksi" rows="10" :value="$content ?? ''" required />
<div class="grid gap-3 md:grid-cols-2">
    <x-ui.input name="document_date" type="date" label="Tanggal dokumen (opsional)" />
    <x-ui.select name="document_version_id" label="Berkas pendukung (opsional)" :options="$documents" placeholder="Tanpa berkas" />
    <x-ui.input name="change_note" label="Catatan perubahan (opsional)" maxlength="500" />
</div>
<fieldset class="space-y-2">
    <legend class="text-sm font-medium text-slate-700">Penerima manfaat (total persentase maksimal 100)</legend>
    @for ($i = 0; $i < 3; $i++)
        <div class="grid gap-2 md:grid-cols-3">
            <div class="space-y-1">
                <label for="b{{ $i }}-name" class="block text-xs text-slate-600">Nama</label>
                <input id="b{{ $i }}-name" name="beneficiaries[{{ $i }}][name]" maxlength="200" value="{{ old('beneficiaries.'.$i.'.name') }}" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
            </div>
            <div class="space-y-1">
                <label for="b{{ $i }}-pct" class="block text-xs text-slate-600">Bagian (%)</label>
                <input id="b{{ $i }}-pct" name="beneficiaries[{{ $i }}][share_percent]" type="number" step="0.01" min="0" max="100" value="{{ old('beneficiaries.'.$i.'.share_percent') }}" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
            </div>
            <div class="space-y-1">
                <label for="b{{ $i }}-desc" class="block text-xs text-slate-600">Keterangan</label>
                <input id="b{{ $i }}-desc" name="beneficiaries[{{ $i }}][share_description]" maxlength="500" value="{{ old('beneficiaries.'.$i.'.share_description') }}" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
            </div>
        </div>
    @endfor
</fieldset>
