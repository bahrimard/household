@props(['id', 'action', 'title', 'message' => null, 'confirm' => 'Ya, lanjutkan', 'method' => 'POST'])
{{-- Konfirmasi untuk aksi yang mencabut, menghapus, atau melepas. "Batal" mendapat fokus awal (aksi aman). --}}
<x-ui.dialog :id="$id" :title="$title">
    <form method="POST" action="{{ $action }}">
        @csrf
        @if ($method !== 'POST') @method($method) @endif
        <div class="flex items-start gap-3">
            <span class="confirm-mark" aria-hidden="true"><x-ui.icon name="alert" /></span>
            <div class="min-w-0 text-sm leading-relaxed text-zinc-600">
                @if ($message)<p>{{ $message }}</p>@endif
                {{ $slot }}
            </div>
        </div>
        <div class="ui-dialog__foot">
            <button type="submit" formmethod="dialog" formnovalidate class="btn btn-secondary" autofocus>Batal</button>
            <button type="submit" class="btn btn-danger">{{ $confirm }}</button>
        </div>
    </form>
</x-ui.dialog>
