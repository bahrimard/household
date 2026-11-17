@php($isEdit = $activity !== null)
<x-layouts.app :title="$isEdit ? 'Ubah aktivitas' : 'Aktivitas baru'">
    <form method="POST" action="{{ $isEdit ? route('activities.update', $activity->id) : route('activities.store') }}" class="space-y-4">
        @csrf
        @if ($isEdit) @method('PUT') @endif
        <x-ui.card>
            <div class="grid gap-3 md:grid-cols-2">
                <div class="md:col-span-2"><x-ui.input name="title" label="Judul" :value="$activity?->title" required maxlength="255" /></div>
                <x-ui.select name="kind" label="Jenis" :options="\App\Modules\Media\Models\ActivityRecord::KINDS" :value="$activity?->kind ?? 'vacation'" />
                <x-ui.select name="status" label="Status" :options="\App\Modules\Media\Models\ActivityRecord::STATUSES" :value="$activity?->status ?? 'planned'" />
                <x-ui.input name="starts_on" type="date" label="Mulai" :value="$activity?->starts_on?->format('Y-m-d') ?? ($householdToday ?? now()->format('Y-m-d'))" required />
                <x-ui.input name="ends_on" type="date" label="Selesai" :value="$activity?->ends_on?->format('Y-m-d')" />
                <div class="md:col-span-2"><x-ui.textarea name="description" label="Deskripsi" :value="$activity?->description" /></div>
            </div>
        </x-ui.card>
        <x-ui.card title="Peserta">
            <div class="grid gap-1 sm:grid-cols-2">
                @foreach ($members as $id => $name)
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="participants[]" value="{{ $id }}" @checked(in_array($id, old('participants', $selected), true)) class="rounded"> {{ $name }}</label>
                @endforeach
            </div>
        </x-ui.card>
        <div class="flex gap-2">
            <x-ui.button>Simpan</x-ui.button>
            <a href="{{ $isEdit ? route('activities.show', $activity->id) : route('activities.index') }}" class="inline-flex items-center rounded-lg px-4 py-2 text-sm ring-1 ring-slate-300 hover:bg-slate-50">Batal</a>
        </div>
    </form>
</x-layouts.app>
