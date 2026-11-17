<x-layouts.app title="Catatan terkunci">
    <x-ui.card>
        <form method="POST" action="{{ route('notes.unlock', $noteId) }}" class="max-w-sm space-y-3">
            @csrf
            <x-ui.input name="passcode" type="password" label="Passcode" autocomplete="off" required />
            <x-ui.button>Buka catatan</x-ui.button>
        </form>
    </x-ui.card>
</x-layouts.app>
