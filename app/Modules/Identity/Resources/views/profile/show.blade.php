<x-layouts.app title="Pengaturan akun">
    @if ($user->deletion_scheduled_at)
        <x-ui.alert type="warning">
            Akun Anda dijadwalkan dihapus pada {{ $user->deletion_scheduled_at->translatedFormat('d M Y') }}.
            <form method="POST" action="{{ route('account.delete.cancel') }}" class="inline">@csrf @method('DELETE')
                <button class="font-medium underline">Batalkan penghapusan</button>
            </form>
        </x-ui.alert>
    @endif

    @if ($recoveryCodes)
        <x-ui.alert type="success">
            <p class="font-medium">Kode pemulihan (simpan di tempat aman; hanya ditampilkan sekali):</p>
            <ul class="mt-2 grid grid-cols-2 gap-1 font-mono text-sm">@foreach ($recoveryCodes as $c)<li>{{ $c }}</li>@endforeach</ul>
        </x-ui.alert>
    @endif

    <x-ui.card title="Profil">
        <form method="POST" action="{{ route('account.update') }}" class="grid gap-4 md:grid-cols-2">
            @csrf @method('PUT')
            <x-ui.input name="name" label="Nama lengkap" :value="$user->name" required />
            <x-ui.input name="display_name" label="Nama tampilan" :value="$profile?->display_name" />
            <x-ui.input name="birth_date" type="date" label="Tanggal lahir (opsional)" :value="$profile?->birth_date?->format('Y-m-d')" />
            <x-ui.select name="gender" label="Jenis kelamin (opsional)" :value="$profile?->gender" placeholder="—"
                         :options="$genders" />
            <x-ui.select name="locale" label="Bahasa" :value="$user->locale" :options="$languages" />
            @include('reference::partials.timezone-select', ['name' => 'timezone', 'label' => 'Zona waktu', 'value' => $user->timezone, 'required' => true])
            <fieldset class="md:col-span-2 space-y-2 text-sm">
                <legend class="font-medium text-slate-700">Privasi: boleh dilihat anggota rumah tangga</legend>
                <label class="flex items-center gap-2"><input type="checkbox" name="share_birth_date" value="1" @checked($profile?->privacy['birth_date'] ?? false)> Tanggal lahir</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="share_phone" value="1" @checked($profile?->privacy['phone'] ?? false)> Nomor telepon</label>
            </fieldset>
            <div class="md:col-span-2"><x-ui.button>Simpan profil</x-ui.button></div>
        </form>
    </x-ui.card>

    @php $hasPassword = $user->password !== null; @endphp
    <x-ui.card title="Kata sandi">
        @unless ($hasPassword)
            <p class="mb-3 text-sm text-slate-600">Anda masuk lewat Google, jadi belum ada kata sandi. Atur satu bila ingin juga bisa masuk dengan email dan kata sandi.</p>
        @endunless
        <form method="POST" action="{{ route('account.password') }}" class="grid gap-4 md:grid-cols-3">
            @csrf @method('PUT')
            @if ($hasPassword)
                <x-ui.input name="current_password" type="password" label="Kata sandi saat ini" required autocomplete="current-password" />
            @endif
            <x-ui.input id="new-password" name="password" type="password" label="Kata sandi baru" required autocomplete="new-password" />
            <x-ui.input name="password_confirmation" type="password" label="Ulangi kata sandi baru" required autocomplete="new-password" />
            <div class="md:col-span-3"><x-ui.button>{{ $hasPassword ? 'Ubah kata sandi' : 'Atur kata sandi' }}</x-ui.button></div>
        </form>
    </x-ui.card>

    <x-ui.card title="Verifikasi dua langkah (MFA)">
        @if ($user->hasTwoFactorEnabled())
            <p class="mb-3 text-sm text-emerald-700">Aktif.</p>
            <form method="POST" action="{{ route('account.2fa.disable') }}" class="flex items-end gap-3">
                @csrf @method('DELETE')
                @if ($hasPassword)
                    <x-ui.input id="mfa-off-password" name="password" type="password" label="Konfirmasi kata sandi" required />
                @else
                    <x-ui.input id="mfa-off-password" name="password" type="email" label="Ketik email akun untuk konfirmasi" required />
                @endif
                <x-ui.button variant="danger">Nonaktifkan</x-ui.button>
            </form>
        @elseif ($mfaSecret)
            <p class="text-sm text-slate-600">Tambahkan ke aplikasi autentikator (Google Authenticator, Aegis, dll) dengan kunci berikut atau URI otpauth:</p>
            <p class="my-2 break-all rounded bg-slate-100 p-2 font-mono text-sm">{{ $mfaSecret }}</p>
            <p class="mb-3 break-all text-xs text-slate-500">{{ $mfaUri }}</p>
            <form method="POST" action="{{ route('account.2fa.confirm') }}" class="flex items-end gap-3">
                @csrf
                <x-ui.input name="code" label="Kode 6 digit" required inputmode="numeric" />
                <x-ui.button>Aktifkan</x-ui.button>
            </form>
            @error('code')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        @else
            <form method="POST" action="{{ route('account.2fa.start') }}">@csrf
                <x-ui.button variant="secondary">Siapkan MFA</x-ui.button>
            </form>
        @endif
    </x-ui.card>

    <x-ui.card title="Nomor telepon (opsional)">
        <p class="mb-3 text-sm text-slate-600">
            @if ($user->phone_verified_at) {{ $user->phone }} <x-ui.badge color="green">terverifikasi</x-ui.badge>
            @else Belum diverifikasi. @endif
        </p>
        <div class="grid gap-4 md:grid-cols-2">
            <form method="POST" action="{{ route('account.phone.send') }}" class="flex items-end gap-3">@csrf
                <x-ui.input name="phone" label="Nomor telepon" placeholder="+62812…" />
                <x-ui.button variant="secondary">Kirim kode</x-ui.button>
            </form>
            <form method="POST" action="{{ route('account.phone.confirm') }}" class="flex items-end gap-3">@csrf
                <x-ui.input name="code" label="Kode" inputmode="numeric" />
                <x-ui.button variant="secondary">Verifikasi</x-ui.button>
            </form>
        </div>
    </x-ui.card>

    <x-ui.card title="Perangkat & sesi">
        <ul class="divide-y divide-slate-100 text-sm">
            @foreach ($devices as $d)
                <li class="flex items-center justify-between py-2">
                    <span>{{ $d->name }} <span class="text-slate-500">· terakhir aktif {{ $d->last_seen_at?->diffForHumans() ?? '—' }}</span>
                        @if ($d->id === $currentDevice)<x-ui.badge color="green">perangkat ini</x-ui.badge>@endif</span>
                    <form method="POST" action="{{ route('account.devices.revoke', $d->id) }}">@csrf @method('DELETE')
                        <button class="text-red-700 hover:underline">Cabut</button>
                    </form>
                </li>
            @endforeach
        </ul>
    </x-ui.card>

    <x-ui.card title="Data & penghapusan akun">
        <p class="mb-3 text-sm text-slate-600">Unduh salinan data pribadi Anda, atau minta penghapusan akun. Data keuangan bersama tetap tersimpan demi integritas pembukuan; identitas Anda dianonimkan setelah masa tenggang {{ \App\Modules\Identity\Application\AccountLifecycle::GRACE_DAYS }} hari.</p>
        <div class="flex flex-wrap items-end gap-4">
            <a href="{{ route('account.export') }}" class="btn btn-secondary">Unduh data saya (JSON)</a>
            @unless ($user->deletion_scheduled_at)
                <form method="POST" action="{{ route('account.delete') }}" class="flex items-end gap-3">@csrf
                    @if ($hasPassword)
                        <x-ui.input id="delete-account-password" name="password" type="password" label="Konfirmasi kata sandi" required />
                    @else
                        <x-ui.input id="delete-account-password" name="password" type="email" label="Ketik email akun untuk konfirmasi" required />
                    @endif
                    <x-ui.button variant="danger">Hapus akun</x-ui.button>
                </form>
            @endunless
        </div>
    </x-ui.card>
</x-layouts.app>
