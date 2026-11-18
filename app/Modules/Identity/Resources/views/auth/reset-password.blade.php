<x-layouts.guest title="Atur ulang kata sandi">
    <form method="POST" action="{{ route('password.update') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <x-ui.input name="email" type="email" label="Email" :value="$email" required />
        <x-ui.input name="password" type="password" label="Kata sandi baru" required autocomplete="new-password" />
        <x-ui.input name="password_confirmation" type="password" label="Ulangi kata sandi" required autocomplete="new-password" />
        <x-ui.button class="w-full" data-loading-text="Menyimpan…">Simpan kata sandi</x-ui.button>
    </form>
</x-layouts.guest>
