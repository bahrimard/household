@php
    $isEdit = $event !== null;
    $val = fn (string $field, $default = null) => old($field, $isEdit ? ($event->{$field} ?? $default) : ($defaults[$field] ?? $default));
    $tz = $isEdit ? $event->timezone : ($defaults['timezone'] ?? 'Asia/Jakarta');
    $startsLocal = $isEdit ? $event->starts_at->setTimezone($tz)->format($event->all_day ? 'Y-m-d' : 'Y-m-d\TH:i') : ($defaults['starts_at'] ?? '');
    $endsLocal = '';
    if ($isEdit && $event->ends_at) {
        $endsLocal = $event->all_day ? $event->ends_at->setTimezone($tz)->subDay()->format('Y-m-d') : $event->ends_at->setTimezone($tz)->format('Y-m-d\TH:i');
    } elseif (! $isEdit) {
        $endsLocal = $defaults['ends_at'] ?? '';
    }
    $freq = old('recurrence_freq', $rule?->freq ?? '');
    $endMode = old('recurrence_end', $rule === null ? 'never' : ($rule->count !== null ? 'count' : ($rule->untilDate !== null ? 'until' : 'never')));
    $byDay = old('recurrence_byday', $rule?->byDay ?? []);
    $selectedPeople = old('participants', $selected);
    $kind = $val('kind', 'event');
@endphp
<x-layouts.app :title="$isEdit ? 'Ubah '.($event->kind === 'task' ? 'tugas' : 'acara') : 'Acara / tugas baru'">
    <form method="POST" action="{{ $isEdit ? route('calendar.events.update', $event->id) : route('calendar.events.store') }}" class="space-y-4">
        @csrf
        @if ($isEdit) @method('PUT') @endif
        <x-ui.card>
            <div class="grid gap-3 md:grid-cols-2">
                <x-ui.select name="kind" label="Jenis" :options="['event' => 'Acara', 'task' => 'Tugas', 'agenda' => 'Agenda']" :value="$kind" />
                <x-ui.select name="calendar_id" label="Kalender" :options="$calendars->pluck('name', 'id')->all()" :value="$val('calendar_id')" />
                <div class="md:col-span-2"><x-ui.input name="title" label="Judul" :value="$val('title')" required maxlength="255" /></div>
                <div class="md:col-span-2"><x-ui.textarea name="description" label="Deskripsi" :value="$val('description')" /></div>
                <label class="flex items-center gap-2 text-sm md:col-span-2"><input type="checkbox" name="all_day" value="1" @checked(old('all_day', $isEdit ? $event->all_day : false)) class="rounded"> Sepanjang hari</label>
                <x-ui.input name="starts_at" type="{{ $isEdit && $event->all_day ? 'date' : 'datetime-local' }}" label="Mulai / jatuh tempo" :value="$startsLocal" required help="Isi tanggal saja bila sepanjang hari." />
                <x-ui.input name="ends_at" type="{{ $isEdit && $event->all_day ? 'date' : 'datetime-local' }}" label="Selesai" :value="$endsLocal" />
                <div class="space-y-1">
                    <label for="timezone" class="block text-sm font-medium text-slate-700">Zona waktu</label>
                    <select id="timezone" name="timezone" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
                        @foreach ($timezones as $z)<option value="{{ $z }}" @selected(old('timezone', $tz) === $z)>{{ $z }}</option>@endforeach
                    </select>
                </div>
                <x-ui.input name="location" label="Lokasi" :value="$val('location')" maxlength="255" />
                <x-ui.input name="category" label="Kategori" :value="$val('category')" maxlength="60" help="mis. sekolah, kesehatan, liburan" />
                <x-ui.select name="priority" label="Prioritas" :options="['low' => 'Rendah', 'normal' => 'Normal', 'high' => 'Tinggi']" :value="$val('priority', 'normal')" />
                <x-ui.select name="responsible_person_id" label="Penanggung jawab" :options="$members" placeholder="—" :value="$val('responsible_person_id')" />
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="visible_to_children" value="1" @checked(old('visible_to_children', $isEdit ? $event->visible_to_children : false)) class="rounded"> Tampilkan ke anak</label>
            </div>
        </x-ui.card>

        <x-ui.card title="Peserta" subtitle="Anggota rumah tangga yang diundang; mereka dapat menerima/menolak.">
            <div class="grid gap-1 sm:grid-cols-2">
                @foreach ($members as $id => $name)
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="participants[]" value="{{ $id }}" @checked(in_array($id, $selectedPeople, true)) class="rounded"> {{ $name }}</label>
                @endforeach
            </div>
        </x-ui.card>

        <x-ui.card title="Pengulangan">
            <div class="grid gap-3 md:grid-cols-3">
                <x-ui.select name="recurrence_freq" label="Ulangi" placeholder="Tidak berulang" :options="['DAILY' => 'Harian', 'WEEKLY' => 'Mingguan', 'MONTHLY' => 'Bulanan', 'YEARLY' => 'Tahunan']" :value="$freq" />
                <x-ui.input name="recurrence_interval" type="number" label="Setiap (interval)" :value="old('recurrence_interval', $rule?->interval ?? 1)" min="1" max="999" />
                <x-ui.select name="recurrence_end" label="Berakhir" :options="['never' => 'Tidak pernah', 'count' => 'Setelah n kali', 'until' => 'Pada tanggal']" :value="$endMode" />
                <x-ui.input name="recurrence_count" type="number" label="Jumlah kemunculan" :value="old('recurrence_count', $rule?->count)" min="1" max="5000" />
                <x-ui.input name="recurrence_until" type="date" label="Sampai tanggal" :value="old('recurrence_until', $rule?->untilDate)" />
                <fieldset class="md:col-span-3">
                    <legend class="text-sm font-medium text-slate-700">Hari (mingguan)</legend>
                    <div class="flex flex-wrap gap-3 text-sm">
                        @foreach (['MO' => 'Sen', 'TU' => 'Sel', 'WE' => 'Rab', 'TH' => 'Kam', 'FR' => 'Jum', 'SA' => 'Sab', 'SU' => 'Min'] as $code => $label)
                            <label class="flex items-center gap-1"><input type="checkbox" name="recurrence_byday[]" value="{{ $code }}" @checked(in_array($code, $byDay, true)) class="rounded"> {{ $label }}</label>
                        @endforeach
                    </div>
                </fieldset>
            </div>
        </x-ui.card>

        <div class="flex gap-2">
            <x-ui.button>Simpan</x-ui.button>
            <a href="{{ $isEdit ? route('calendar.events.show', $event->id) : route('calendar.index') }}" class="inline-flex items-center rounded-lg px-4 py-2 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Batal</a>
        </div>
    </form>
</x-layouts.app>
