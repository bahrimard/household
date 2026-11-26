<x-layouts.app :title="$document->title">
    @include('legacy::partials.tabs')
    <x-ui.card>
        @if ($canManage)
            <x-slot:actions>
                <button type="button" class="btn btn-secondary" command="show-modal" commandfor="dlg-doc-edit"><x-ui.icon name="pencil" size="h-4 w-4" /> Ubah data</button>
                <form method="POST" action="{{ route('documents.destroy', $document->id) }}" data-confirm="Dokumen dan berkas terenkripsinya dihapus dan tidak bisa dipulihkan.">
                    @csrf @method('DELETE')
                    <x-ui.button variant="danger"><x-ui.icon name="trash" size="h-4 w-4" /> Hapus dokumen</x-ui.button>
                </form>
            </x-slot:actions>
        @endif
        <div class="mb-3 flex flex-wrap items-center gap-2 text-xs text-slate-500">
            <x-ui.badge>{{ \App\Modules\Legacy\Application\DocumentService::CATEGORY_LABELS[$document->category] ?? $document->category }}</x-ui.badge>
            @if ($document->classification === 'highly_sensitive')<x-ui.badge color="red">sangat sensitif</x-ui.badge>@endif
            @if ($document->legacy_shareable)<x-ui.badge color="blue">arsip warisan</x-ui.badge>@endif
            @unless ($isOwner)<x-ui.badge color="amber">dibagikan kepada Anda (hanya baca)</x-ui.badge>@endunless
        </div>

        <h2 class="mb-2 text-base font-semibold">Riwayat versi</h2>
        <ul class="divide-y divide-slate-100 text-sm">
            @foreach ($versions as $v)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span>
                        <span class="font-medium">v{{ $v['number'] }}</span> {{ $v['name'] }}
                        <span class="text-xs text-slate-500">· {{ number_format($v['size'] / 1024, 1) }} KB · {{ $v['created_at']?->diffForHumans() }}</span>
                        @if ($v['note'])<span class="block text-xs text-slate-500">{{ $v['note'] }}</span>@endif
                    </span>
                    <a href="{{ route('documents.download', [$document->id, $v['id']]) }}" class="btn btn-secondary">Unduh</a>
                </li>
            @endforeach
        </ul>
    </x-ui.card>

    @if ($canManage)
        <x-ui.card title="Unggah versi baru" subtitle="Versi lama tetap tersimpan dan tidak dapat diubah.">
            <form method="POST" action="{{ route('documents.versions.store', $document->id) }}" enctype="multipart/form-data" class="grid gap-3 md:grid-cols-2">
                @csrf
                <x-ui.input name="file" type="file" label="Berkas" required />
                <x-ui.input name="change_note" label="Catatan perubahan" maxlength="500" />
                <div><x-ui.button>Unggah versi</x-ui.button></div>
            </form>
        </x-ui.card>

        <x-ui.dialog id="dlg-doc-edit" title="Ubah data dokumen" subtitle="{{ $document->title }}" class="ui-dialog-wide" :open="$errors->any() && old('_dialog') === 'doc-edit'">
            <form method="POST" action="{{ route('documents.update', $document->id) }}" class="form-grid">
                @csrf @method('PUT')
                <input type="hidden" name="_dialog" value="doc-edit">
                <x-ui.input name="title" label="Judul" :value="$document->title" maxlength="200" required />
                <x-ui.select name="category" label="Kategori" :value="$document->category" :options="\App\Modules\Legacy\Application\DocumentService::CATEGORY_LABELS" />
                <x-ui.select name="classification" label="Klasifikasi" :value="$document->classification"
                             :options="['highly_sensitive' => 'Sangat sensitif', 'private' => 'Pribadi', 'restricted' => 'Terbatas', 'shared' => 'Bersama rumah tangga']" />
                <label class="span-all flex items-center gap-3 text-sm"><input type="checkbox" name="legacy_shareable" value="1" @checked($document->legacy_shareable)> Arsip warisan</label>
                <div class="ui-dialog__foot span-all"><button type="submit" formmethod="dialog" formnovalidate class="btn btn-secondary">Batal</button><x-ui.button><x-ui.icon name="check" size="h-4 w-4" /> Simpan</x-ui.button></div>
            </form>
        </x-ui.dialog>
    @endif

    @if ($isOwner)
        <x-ui.card title="Berbagi sementara" subtitle="Penerima hanya dapat membaca; berakhir otomatis dan dapat dicabut.">
            <ul class="mb-4 divide-y divide-slate-100 text-sm">
                @forelse ($shares as $s)
                    <li class="flex items-center justify-between py-2">
                        <span>{{ $s['name'] }} <span class="text-xs text-slate-500">sampai {{ $s['expires_at'] ? \Illuminate\Support\Carbon::parse($s['expires_at'])->timezone(config('app.timezone'))->format('d M Y H:i') : '-' }}</span></span>
                        <form method="POST" action="{{ route('documents.share.revoke', [$document->id, $s['id']]) }}">@csrf @method('DELETE')<x-ui.button variant="secondary">Cabut</x-ui.button></form>
                    </li>
                @empty
                    <li class="py-2 text-slate-500">Belum dibagikan.</li>
                @endforelse
            </ul>
            @if ($candidates !== [])
                <form method="POST" action="{{ route('documents.share', $document->id) }}" class="grid gap-3 sm:grid-cols-4 sm:items-end">
                    @csrf
                    <x-ui.select name="user_id" label="Bagikan kepada" :options="$candidates" placeholder="Pilih anggota" />
                    <x-ui.input name="days" type="number" label="Hari" value="7" min="0" max="365" />
                    <x-ui.input name="hours" type="number" label="Jam" value="0" min="0" max="24" />
                    <x-ui.button>Bagikan</x-ui.button>
                </form>
            @endif
        </x-ui.card>
    @endif
</x-layouts.app>
