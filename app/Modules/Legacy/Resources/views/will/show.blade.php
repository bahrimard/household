<x-layouts.app :title="$will->title">
    @include('legacy::partials.tabs')
    <x-ui.alert type="warning">Catatan digital, bukan wasiat yang sah secara hukum. Keabsahan dan pelaksanaan mengikuti hukum yurisdiksi.</x-ui.alert>

    <x-ui.card>
        <div class="mb-3 flex flex-wrap items-center gap-2 text-xs text-slate-500">
            <x-ui.badge :color="['draft' => 'slate', 'active' => 'green', 'revoked' => 'red'][$will->status]">{{ ['draft' => 'draf', 'active' => 'aktif', 'revoked' => 'dicabut'][$will->status] }}</x-ui.badge>
            @if ($current)<span>Versi {{ $current->version_number }} · disegel {{ $current->sealed_at?->diffForHumans() }}</span>@endif
            @unless ($isOwner)<x-ui.badge color="amber">akses darurat (hanya baca)</x-ui.badge>@endunless
        </div>

        @if ($current)
            <div class="whitespace-pre-wrap break-words text-sm text-slate-800">{{ $current->content }}</div>
            @if ($current->change_note)<p class="mt-2 text-xs text-slate-500">Catatan versi: {{ $current->change_note }}</p>@endif
            @if ($current->document_date)<p class="text-xs text-slate-500">Tanggal dokumen: {{ $current->document_date->format('d M Y') }}</p>@endif
            @if ($linkedDocument)
                <p class="mt-2 text-sm"><a class="text-brand-700 hover:underline" href="{{ route('documents.download', [$linkedDocument['document_id'], $linkedDocument['version_id']]) }}">Unduh berkas pendukung: {{ $linkedDocument['title'] }}</a></p>
            @endif
        @endif

        @if (count($beneficiaries) > 0)
            <h2 class="mb-1 mt-4 text-base font-semibold">Penerima manfaat</h2>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($beneficiaries as $b)
                    <li class="py-2">{{ $b->name }} @if ($b->share_percent !== null)<span class="text-slate-500">· {{ rtrim(rtrim($b->share_percent, '0'), '.') }}%</span>@endif @if ($b->share_description)<span class="text-slate-500">· {{ $b->share_description }}</span>@endif</li>
                @endforeach
            </ul>
        @endif

        @if ($isOwner && $will->status !== 'revoked')
            <div class="mt-4 flex flex-wrap gap-2">
                @if ($will->status === 'draft')
                    <form method="POST" action="{{ route('will.activate', $will->id) }}">@csrf<x-ui.button>Tandai aktif</x-ui.button></form>
                @endif
                <form method="POST" action="{{ route('will.revoke', $will->id) }}" onsubmit="return confirm('Cabut catatan wasiat ini? Tindakan ini final.')">@csrf<x-ui.button variant="danger">Cabut</x-ui.button></form>
            </div>
            <form method="POST" action="{{ route('will.legacy', $will->id) }}" class="mt-3 flex items-center gap-3 text-sm">
                @csrf @method('PUT')
                <label class="flex items-center gap-2"><input type="checkbox" name="legacy_shareable" value="1" @checked($will->legacy_shareable)> Sertakan dalam arsip warisan</label>
                <x-ui.button variant="secondary">Simpan</x-ui.button>
            </form>
        @endif
    </x-ui.card>

    @if ($isOwner && $will->status !== 'revoked')
        <x-ui.card title="Versi baru" subtitle="Versi sebelumnya tidak berubah.">
            <form method="POST" action="{{ route('will.versions.store', $will->id) }}" class="space-y-4">
                @csrf
                @include('legacy::will._fields', ['documents' => $documents, 'content' => $current?->content])
                <x-ui.button>Segel versi baru</x-ui.button>
            </form>
        </x-ui.card>
    @endif

    <x-ui.card title="Riwayat versi">
        <ul class="divide-y divide-slate-100 text-sm">
            @foreach ($versions as $v)
                <li class="py-2">Versi {{ $v->version_number }} · {{ $v->sealed_at?->translatedFormat('d M Y H:i') }} @if ($v->change_note)<span class="text-slate-500">· {{ $v->change_note }}</span>@endif</li>
            @endforeach
        </ul>
    </x-ui.card>
</x-layouts.app>
