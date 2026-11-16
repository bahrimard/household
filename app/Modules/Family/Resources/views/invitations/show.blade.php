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
                    <x-ui.button class="w-full">Terima undangan</x-ui.button>
                </form>
            @endif
        @else
            <div class="mt-4 flex gap-3">
                <a href="{{ route('login') }}" class="flex-1 rounded-lg bg-brand-600 py-2 text-center text-sm font-medium text-white hover:bg-brand-700">Masuk</a>
                <a href="{{ route('register') }}" class="flex-1 rounded-lg bg-white py-2 text-center text-sm font-medium ring-1 ring-slate-300 hover:bg-slate-50">Daftar</a>
            </div>
        @endauth
    @endif
</x-layouts.guest>
