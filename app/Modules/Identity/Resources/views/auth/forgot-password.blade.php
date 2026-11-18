<x-layouts.guest title="Lupa kata sandi">
    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <p class="text-sm text-slate-600">Masukkan email akun Anda. Kami akan mengirim tautan untuk mengatur ulang kata sandi.</p>
        <x-ui.input name="email" type="email" label="Email" required autofocus />
        <x-ui.button class="w-full" data-loading-text="Mengirim…">Kirim tautan reset</x-ui.button>
    </form>
    <p class="mt-4 text-center text-sm"><a class="text-brand-700 hover:underline" href="{{ route('login') }}">Kembali ke halaman masuk</a></p>
</x-layouts.guest>
