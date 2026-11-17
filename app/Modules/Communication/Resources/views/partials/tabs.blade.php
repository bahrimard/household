<nav class="flex flex-wrap gap-2" aria-label="Bagian komunikasi">
    <a href="{{ route('chat.index') }}" class="tab" @if (request()->routeIs('chat.index', 'chat.show')) aria-current="page" @endif>Obrolan</a>
    <a href="{{ route('notes.index') }}" class="tab" @if (request()->routeIs('notes.*')) aria-current="page" @endif>Catatan rahasia</a>
    <a href="{{ route('chat.policies') }}" class="tab" @if (request()->routeIs('chat.policies*')) aria-current="page" @endif>Obrolan anak</a>
</nav>
