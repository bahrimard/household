<x-layouts.guest title="Buat akun">
    @if ($googleEnabled)
        <x-ui.google-button label="Daftar dengan Google" />
        <p class="mt-2 text-center text-xs text-slate-600">Tanpa formulir dan tanpa verifikasi email. Nama dan lainnya bisa diubah nanti di profil.</p>
        <p class="my-4 flex items-center gap-3 text-xs text-slate-500" role="separator"><span class="h-px flex-1 bg-slate-200"></span>atau daftar dengan email<span class="h-px flex-1 bg-slate-200"></span></p>
    @endif
    <form method="POST" action="{{ route('register') }}" class="space-y-4">
        @csrf
        <x-ui.input name="name" label="Nama lengkap" required :autofocus="! $googleEnabled" autocomplete="name" />
        <x-ui.input name="email" type="email" label="Email" required autocomplete="username" />
        <x-ui.input name="password" type="password" label="Kata sandi" required autocomplete="new-password"
                    help="Minimal 10 karakter, mengandung huruf besar, huruf kecil, dan angka." />
        <x-ui.input name="password_confirmation" type="password" label="Ulangi kata sandi" required autocomplete="new-password" />
        <x-ui.button class="w-full" data-loading-text="Mendaftarkan…">Daftar</x-ui.button>
    </form>
    <p class="mt-4 text-center text-sm">Sudah punya akun? <a class="text-brand-700 hover:underline" href="{{ route('login') }}">Masuk</a></p>
</x-layouts.guest>
