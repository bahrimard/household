@props(['id', 'title', 'subtitle' => null, 'open' => false])
{{-- Dialog modal bawaan peramban: fokus, Esc, dan latar inert disediakan <dialog>. Dibuka dengan
     <button command="show-modal" commandfor="{{ $id }}">; ditutup lewat tombol form method="dialog". --}}
<dialog id="{{ $id }}" closedby="any" aria-labelledby="{{ $id }}-title" @if ($open) data-autoopen @endif {{ $attributes->class(['ui-dialog']) }}>
    <header class="ui-dialog__head">
        <div class="min-w-0">
            <h2 id="{{ $id }}-title">{{ $title }}</h2>
            @if ($subtitle)<p>{{ $subtitle }}</p>@endif
        </div>
        <form method="dialog">
            <button class="icon-btn" aria-label="Tutup" title="Tutup"><x-ui.icon name="x" /></button>
        </form>
    </header>
    <div class="ui-dialog__body">{{ $slot }}</div>
</dialog>
