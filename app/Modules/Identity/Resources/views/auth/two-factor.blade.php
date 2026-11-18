<x-layouts.guest title="Verifikasi dua langkah">
    <form method="POST" action="{{ route('two-factor.challenge') }}" class="space-y-4">
        @csrf
        <p class="text-sm text-slate-600">Masukkan kode 6 digit dari aplikasi autentikator, atau salah satu kode pemulihan.</p>
        <x-ui.input name="code" label="Kode" required autofocus autocomplete="one-time-code" inputmode="numeric" />
        <x-ui.button class="w-full" data-loading-text="Memverifikasi…">Verifikasi</x-ui.button>
    </form>
</x-layouts.guest>
