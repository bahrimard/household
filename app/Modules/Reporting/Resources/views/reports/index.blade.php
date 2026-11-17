<x-layouts.app title="Laporan" :wide="true">
    @forelse ($groups as $module => $links)
        <x-ui.card :title="$module">
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($links as $link)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div>
                            <a href="{{ route($link->routeName) }}" class="font-medium text-brand-700 hover:underline">{{ $link->title }}</a>
                            <span class="block text-slate-500">{{ $link->description }}</span>
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @empty
        <x-ui.card><p class="text-sm text-slate-500">Belum ada laporan yang tersedia untuk peran Anda.</p></x-ui.card>
    @endforelse

    <x-ui.card title="Laporan tersimpan" subtitle="Pintasan ke laporan dengan parameter tertentu.">
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($saved as $item)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <div>
                        <a href="{{ route('reports.saved.show', $item['definition']->id) }}" class="font-medium text-brand-700 hover:underline">{{ $item['definition']->name }}</a>
                        <x-ui.badge :color="$item['definition']->visibility === 'household' ? 'blue' : 'slate'">{{ $item['definition']->visibility === 'household' ? 'rumah tangga' : 'pribadi' }}</x-ui.badge>
                        <span class="text-slate-500">{{ $item['link']->title }}</span>
                    </div>
                    @if ($item['definition']->user_id === $userId)
                        <form method="POST" action="{{ route('reports.saved.destroy', $item['definition']->id) }}" onsubmit="return confirm('Hapus laporan tersimpan ini?')">
                            @csrf @method('DELETE')
                            <button class="text-red-700 hover:underline">Hapus</button>
                        </form>
                    @endif
                </li>
            @empty
                <li class="py-2 text-slate-500">Belum ada laporan tersimpan.</li>
            @endforelse
        </ul>

        @if (count($reportOptions) > 0)
            <form method="POST" action="{{ route('reports.saved.store') }}" class="mt-4 grid gap-4 border-t border-slate-100 pt-4 md:grid-cols-2">
                @csrf
                <x-ui.input name="name" label="Nama laporan" required maxlength="120" />
                <x-ui.select name="report_key" label="Laporan" :options="$reportOptions" />
                <x-ui.textarea name="parameters" label="Parameter (satu per baris, kunci=nilai)" :rows="3" />
                <x-ui.select name="visibility" label="Terlihat oleh" :options="['personal' => 'Hanya saya', 'household' => 'Seluruh rumah tangga']" value="personal" />
                <div class="md:col-span-2"><x-ui.button>Simpan laporan</x-ui.button></div>
            </form>
        @endif
    </x-ui.card>
</x-layouts.app>
