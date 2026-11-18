<x-layouts.guest title="Buat akun">
    <form method="POST" action="{{ route('register') }}" class="space-y-4">
        @csrf
        <x-ui.input name="name" label="Nama lengkap" required autofocus autocomplete="name" />
        <x-ui.input name="email" type="email" label="Email" required autocomplete="username" />
        <x-ui.input name="password" type="password" label="Kata sandi" required autocomplete="new-password"
                    help="Minimal 10 karakter, mengandung huruf besar, huruf kecil, dan angka." />
        <x-ui.input name="password_confirmation" type="password" label="Ulangi kata sandi" required autocomplete="new-password" />
        <x-ui.button class="w-full" data-loading-text="Mendaftarkan…">Daftar</x-ui.button>
    </form>
    <p class="mt-4 text-center text-sm">Sudah punya akun? <a class="text-brand-700 hover:underline" href="{{ route('login') }}">Masuk</a></p>
</x-layouts.guest>
