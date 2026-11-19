<x-layouts.guest title="Masuk">
    @if ($googleEnabled)
        <x-ui.google-button label="Masuk dengan Google" />
        <p class="my-4 flex items-center gap-3 text-xs text-slate-500" role="separator"><span class="h-px flex-1 bg-slate-200"></span>atau pakai email<span class="h-px flex-1 bg-slate-200"></span></p>
    @endif
    <form method="POST" action="{{ route('login') }}" class="space-y-4">
        @csrf
        <x-ui.input name="email" type="email" label="Email" required :autofocus="! $googleEnabled" autocomplete="username" />
        <x-ui.input name="password" type="password" label="Kata sandi" required autocomplete="current-password" />
        <label class="flex items-center gap-2 text-sm text-slate-600">
            <input type="checkbox" name="remember" value="1" class="rounded border-slate-300"> Ingat saya
        </label>
        <x-ui.button class="w-full" data-loading-text="Masuk…">Masuk</x-ui.button>
    </form>
    <div class="mt-4 flex justify-between text-sm">
        <a class="text-brand-700 hover:underline" href="{{ route('password.request') }}">Lupa kata sandi?</a>
        <a class="text-brand-700 hover:underline" href="{{ route('register') }}">Buat akun</a>
    </div>
</x-layouts.guest>
