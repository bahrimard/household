<x-layouts.guest title="Undangan rumah tangga">
    @if (! $invitation)
        <x-ui.alert type="error">Undangan tidak ditemukan.</x-ui.alert>
    @elseif ($invitation->status !== 'pending')
        <x-ui.alert type="warning">Undangan ini sudah tidak berlaku ({{ $invitation->status }}). Minta undangan baru kepada pengundang.</x-ui.alert>
    @else
        <p class="text-sm text-slate-700">Anda diundang bergabung ke rumah tangga <strong>{{ $household?->name }}</strong> untuk email <strong>{{ $invitation->email }}</strong>.</p>
        @auth
            @if ($emailMismatch)
                <x-ui.alert type="error" class="mt-4">Anda masuk sebagai {{ auth()->user()->email }}, bukan {{ $invitation->email }}. Keluar dan masuk dengan akun yang sesuai.</x-ui.alert>
            @else
                <form method="POST" action="{{ route('invitations.accept', $token) }}" class="mt-4 space-y-4">
                    @csrf
                    @if ($relationship)
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="confirm_relationship" value="1" class="mt-1" checked>
                            <span>{{ $relationship }}. Saya mengonfirmasi relasi ini.</span>
                        </label>
                    @endif
                    <x-ui.button class="w-full">Gabung ke {{ $household?->name }}</x-ui.button>
                </form>
            @endif
        @else
            {{-- Satu langkah: daftar atau masuk langsung di sini. Email diambil dari undangan (tautan hanya dikirim ke email itu). --}}
            @if ($errors->has('invitation'))
                <x-ui.alert type="error" class="mt-4">{{ $errors->first('invitation') }}</x-ui.alert>
            @endif

            @if ($accountExists)
                <form method="POST" action="{{ route('login') }}" class="mt-4 space-y-4">
                    @csrf
                    <input type="hidden" name="invitation" value="{{ $token }}">
                    <input type="hidden" name="email" value="{{ $invitation->email }}">
                    @if ($errors->has('email'))
                        <x-ui.alert type="error">{{ $errors->first('email') }}</x-ui.alert>
                    @endif
                    <p class="text-sm text-slate-600">Email ini sudah punya akun. Masukkan kata sandi untuk masuk dan langsung bergabung.</p>
                    <x-ui.input name="password" type="password" label="Kata sandi" required autofocus autocomplete="current-password" />
                    @if ($relationship)
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="confirm_relationship" value="1" class="mt-1" checked>
                            <span>{{ $relationship }}. Saya mengonfirmasi relasi ini.</span>
                        </label>
                    @endif
                    <x-ui.button class="w-full" data-loading-text="Masuk…">Masuk dan gabung</x-ui.button>
                    <p class="text-center text-sm"><a class="text-brand-700 hover:underline" href="{{ route('password.request') }}">Lupa kata sandi?</a></p>
                </form>
            @else
                <form method="POST" action="{{ route('register') }}" class="mt-4 space-y-4">
                    @csrf
                    <input type="hidden" name="invitation" value="{{ $token }}">
                    @if ($errors->has('email'))
                        <x-ui.alert type="error">{{ $errors->first('email') }}</x-ui.alert>
                    @endif
                    <x-ui.input name="name" label="Nama lengkap" required autofocus autocomplete="name" />
                    <x-ui.input name="password" type="password" label="Kata sandi" required autocomplete="new-password"
                                help="Minimal 10 karakter, mengandung huruf besar, huruf kecil, dan angka." />
                    <x-ui.input name="password_confirmation" type="password" label="Ulangi kata sandi" required autocomplete="new-password" />
                    @if ($relationship)
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="confirm_relationship" value="1" class="mt-1" checked>
                            <span>{{ $relationship }}. Saya mengonfirmasi relasi ini.</span>
                        </label>
                    @endif
                    <p class="text-xs text-slate-600">Email {{ $invitation->email }} sudah terverifikasi lewat undangan ini; tidak perlu verifikasi lagi.</p>
                    <x-ui.button class="w-full" data-loading-text="Mendaftarkan…">Buat akun dan gabung</x-ui.button>
                </form>
            @endif
        @endauth
    @endif
</x-layouts.guest>
