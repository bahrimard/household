<x-layouts.app title="Akses darurat">
    @include('legacy::partials.tabs')
    <x-ui.alert type="info">Kontak yang Anda tunjuk dapat meminta akses baca sementara ke dokumen dan wasiat yang Anda tandai sebagai arsip warisan. Anda diberi tahu dan dapat menolak selama masa tunggu. Akses tidak melewati enkripsi atau pembatasan hukum.</x-ui.alert>

    <x-ui.card title="Permintaan masuk (ke saya)">
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($incoming as $r)
                <li class="space-y-1 py-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span><span class="font-medium">{{ $r['requester'] }}</span>
                            <x-ui.badge :color="['pending' => 'amber', 'approved' => 'green', 'denied' => 'red', 'cancelled' => 'slate', 'expired' => 'slate'][$r['status']]">{{ ['pending' => 'menunggu', 'approved' => 'disetujui', 'denied' => 'ditolak', 'cancelled' => 'dibatalkan', 'expired' => 'berakhir'][$r['status']] }}</x-ui.badge>
                        </span>
                        @if ($r['status'] === 'pending')
                            <span class="flex gap-2">
                                <form method="POST" action="{{ route('legacy.requests.deny', $r['id']) }}">@csrf<x-ui.button variant="danger">Tolak</x-ui.button></form>
                                <form method="POST" action="{{ route('legacy.requests.approve', $r['id']) }}" onsubmit="return confirm('Setujui sekarang tanpa menunggu masa tunggu?')">@csrf<x-ui.button variant="secondary">Setujui sekarang</x-ui.button></form>
                            </span>
                        @endif
                    </div>
                    <p class="text-slate-600">Alasan: {{ $r['reason'] }}</p>
                    @if ($r['status'] === 'pending')<p class="text-xs text-slate-500">Dapat ditolak sampai {{ $r['wait_until']->timezone(config('app.timezone'))->format('d M Y H:i') }}; setelah itu diproses sesuai kebijakan aktivasi.</p>@endif
                    @if ($r['access_expires_at'] && $r['status'] === 'approved')<p class="text-xs text-slate-500">Akses berakhir {{ $r['access_expires_at']->timezone(config('app.timezone'))->format('d M Y H:i') }}.</p>@endif
                </li>
            @empty
                <li class="py-4 text-slate-500">Tidak ada permintaan.</li>
            @endforelse
        </ul>
    </x-ui.card>

    <x-ui.card title="Kontak kepercayaan saya">
        <ul class="mb-4 divide-y divide-slate-100 text-sm">
            @forelse ($contacts as $c)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span>{{ $c['name'] }} <x-ui.badge>{{ $roles[$c['role']] }}</x-ui.badge>
                        <span class="text-xs text-slate-500">masa tunggu {{ $c['wait'] }} hari · akses {{ $c['days'] }} hari · {{ $scopes[$c['scope']] }}</span></span>
                    <form method="POST" action="{{ route('legacy.contacts.revoke', $c['id']) }}" onsubmit="return confirm('Cabut penunjukan ini?')">@csrf @method('DELETE')<x-ui.button variant="secondary">Cabut</x-ui.button></form>
                </li>
            @empty
                <li class="py-2 text-slate-500">Belum ada kontak.</li>
            @endforelse
        </ul>
        <form method="POST" action="{{ route('legacy.contacts.store') }}" class="grid gap-3 md:grid-cols-3">
            @csrf
            <x-ui.input name="email" type="email" label="Email akun kontak" required />
            <x-ui.select name="role" label="Peran" value="emergency" :options="$roles" />
            <x-ui.select name="activation_policy" label="Kebijakan aktivasi" value="auto_after_wait" :options="$policies" />
            <x-ui.input name="waiting_period_days" type="number" label="Masa tunggu (hari)" value="7" min="1" max="90" required />
            <x-ui.input name="access_days" type="number" label="Lama akses baca (hari)" value="30" min="1" max="365" required />
            <x-ui.select name="scope" label="Cakupan" value="all" :options="$scopes" />
            <div class="md:col-span-3"><x-ui.button>Tunjuk kontak</x-ui.button></div>
        </form>
    </x-ui.card>

    <x-ui.card title="Saya ditunjuk sebagai kontak">
        <ul class="mb-4 divide-y divide-slate-100 text-sm">
            @forelse ($asContact as $c)
                <li class="space-y-2 py-3">
                    <p><span class="font-medium">{{ $c['owner'] }}</span> <x-ui.badge>{{ $roles[$c['role']] }}</x-ui.badge> <span class="text-xs text-slate-500">masa tunggu {{ $c['wait'] }} hari</span></p>
                    <form method="POST" action="{{ route('legacy.requests.store') }}" class="grid gap-2 md:grid-cols-3 md:items-end">
                        @csrf
                        <input type="hidden" name="contact_id" value="{{ $c['id'] }}">
                        <div class="md:col-span-2"><x-ui.textarea name="reason" label="Alasan permintaan akses darurat" rows="2" /></div>
                        <x-ui.button>Ajukan akses darurat</x-ui.button>
                    </form>
                </li>
            @empty
                <li class="py-2 text-slate-500">Anda belum ditunjuk sebagai kontak siapa pun.</li>
            @endforelse
        </ul>
        <h3 class="mb-1 text-sm font-semibold">Permintaan saya</h3>
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($outgoing as $r)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span><x-ui.badge :color="['pending' => 'amber', 'approved' => 'green', 'denied' => 'red', 'cancelled' => 'slate', 'expired' => 'slate'][$r['status']]">{{ ['pending' => 'menunggu', 'approved' => 'disetujui', 'denied' => 'ditolak', 'cancelled' => 'dibatalkan', 'expired' => 'berakhir'][$r['status']] }}</x-ui.badge>
                        @if ($r['status'] === 'pending')<span class="text-xs text-slate-500">akses setelah {{ $r['wait_until']->timezone(config('app.timezone'))->format('d M Y H:i') }} bila tidak ditolak</span>@endif
                        @if ($r['status'] === 'approved' && $r['access_expires_at'])<a href="{{ route('legacy.archive') }}" class="text-brand-700 hover:underline">Buka arsip</a> <span class="text-xs text-slate-500">sampai {{ $r['access_expires_at']->timezone(config('app.timezone'))->format('d M Y H:i') }}</span>@endif
                    </span>
                    @if ($r['status'] === 'pending')
                        <form method="POST" action="{{ route('legacy.requests.cancel', $r['id']) }}">@csrf<x-ui.button variant="secondary">Batalkan</x-ui.button></form>
                    @endif
                </li>
            @empty
                <li class="py-2 text-slate-500">Belum ada permintaan.</li>
            @endforelse
        </ul>
    </x-ui.card>
</x-layouts.app>
