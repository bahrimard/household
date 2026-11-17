<x-layouts.app title="Pengaturan">
    <div class="grid gap-4 sm:grid-cols-2">
        <x-ui.card title="Akun" subtitle="Profil, kata sandi, autentikasi dua langkah, perangkat, ekspor dan hapus data.">
            <a href="{{ route('account.show') }}" class="text-sm font-medium text-brand-700 hover:underline">Buka pengaturan akun</a>
        </x-ui.card>

        @if ($hasHousehold)
            <x-ui.card title="Rumah tangga" subtitle="Anggota, peran, undangan, dan data rumah tangga.">
                <a href="{{ route('household.show') }}" class="text-sm font-medium text-brand-700 hover:underline">Buka pengaturan rumah tangga</a>
            </x-ui.card>
        @endif

        @if ($canIntegrations)
            <x-ui.card title="Integrasi" subtitle="Hubungkan Google Calendar dan YouTube milik Anda.">
                <a href="{{ route('settings.integrations') }}" class="text-sm font-medium text-brand-700 hover:underline">Kelola integrasi</a>
            </x-ui.card>
        @endif

        @if ($canReports)
            <x-ui.card title="Laporan tersimpan" subtitle="Pintasan laporan dengan parameter tertentu.">
                <a href="{{ route('reports.index') }}" class="text-sm font-medium text-brand-700 hover:underline">Buka pusat Laporan</a>
            </x-ui.card>
        @endif
    </div>
</x-layouts.app>
