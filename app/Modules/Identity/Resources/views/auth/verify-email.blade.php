<x-layouts.guest title="Verifikasi email">
    <p class="mb-4 text-sm text-slate-600">Kami telah mengirim tautan verifikasi ke <strong>{{ auth()->user()->email }}</strong>. Klik tautan itu untuk mulai menggunakan aplikasi.</p>
    <form method="POST" action="{{ route('verification.send') }}">
        @csrf
        <x-ui.button class="w-full" data-loading-text="Mengirim…">Kirim ulang email verifikasi</x-ui.button>
    </form>
    <form method="POST" action="{{ route('logout') }}" class="mt-3 text-center">@csrf
        <button class="text-sm text-slate-500 hover:underline">Keluar</button>
    </form>
</x-layouts.guest>
