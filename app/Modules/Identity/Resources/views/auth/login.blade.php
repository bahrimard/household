<x-layouts.guest title="Masuk">
    <form method="POST" action="{{ route('login') }}" class="space-y-4">
        @csrf
        <x-ui.input name="email" type="email" label="Email" required autofocus autocomplete="username" />
        <x-ui.input name="password" type="password" label="Kata sandi" required autocomplete="current-password" />
        <label class="flex items-center gap-2 text-sm text-slate-600">
            <input type="checkbox" name="remember" value="1" class="rounded border-slate-300"> Ingat saya
        </label>
        <x-ui.button class="w-full" data-loading-text="Masuk…">Masuk</x-ui.button>
    </form>
    @if (config('services.google.client_id'))
        <a href="{{ route('google.redirect') }}" class="mt-3 block rounded-lg bg-white py-2 text-center text-sm font-medium text-slate-700 ring-1 ring-slate-300 hover:bg-slate-50">Masuk dengan Google</a>
    @endif
    <div class="mt-4 flex justify-between text-sm">
        <a class="text-brand-700 hover:underline" href="{{ route('password.request') }}">Lupa kata sandi?</a>
        <a class="text-brand-700 hover:underline" href="{{ route('register') }}">Buat akun</a>
    </div>
</x-layouts.guest>
