<x-layouts.app title="Integrasi">
    @unless ($configured)
        <x-ui.alert type="warning">
            Kredensial Google (<code>GOOGLE_CLIENT_ID</code> dan <code>GOOGLE_CLIENT_SECRET</code>) belum dikonfigurasi. Selama itu, fitur yang bergantung pada
            Google memakai adapter simulasi dan tidak terhubung ke Google sungguhan.
        </x-ui.alert>
    @endunless

    <x-ui.card title="Google (Calendar dan YouTube)" subtitle="Akses hanya atas nama Anda dan dapat diputus kapan saja.">
        @if ($connection)
            <p class="text-sm"><x-ui.badge color="green">Terhubung</x-ui.badge> sejak {{ $connection->created_at->timezone(auth()->user()->timezone)->translatedFormat('d M Y H:i') }}</p>
            <ul class="mt-2 list-inside list-disc text-sm text-slate-600">
                @foreach ($connection->scopes as $scope)<li>{{ $scope }}</li>@endforeach
            </ul>
            <form method="POST" action="{{ route('integrations.google.disconnect') }}" class="mt-4" onsubmit="return confirm('Putuskan koneksi Google?')">
                @csrf @method('DELETE')
                <x-ui.button variant="danger">Putuskan koneksi</x-ui.button>
            </form>
        @else
            <p class="text-sm text-slate-600">Belum terhubung. Izin yang akan diminta:</p>
            <ul class="mt-2 list-inside list-disc text-sm text-slate-600">
                @foreach ($scopes as $scope)<li>{{ $scope }}</li>@endforeach
            </ul>
            <form method="POST" action="{{ route('integrations.google.connect') }}" class="mt-4">
                @csrf
                <x-ui.button :disabled="! $configured">Hubungkan akun Google</x-ui.button>
            </form>
        @endif
    </x-ui.card>
</x-layouts.app>
