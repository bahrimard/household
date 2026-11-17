<x-layouts.app title="Obrolan">
    @include('communication::partials.tabs')

    <div class="grid gap-4 md:grid-cols-3">
        <x-ui.card title="Percakapan" class="md:col-span-2">
            <ul class="divide-y divide-slate-100 text-sm" aria-label="Daftar percakapan">
                @forelse ($conversations as $c)
                    <li>
                        <a href="{{ route('chat.show', $c['id']) }}" class="flex items-center justify-between gap-3 py-3 hover:bg-slate-50">
                            <span class="min-w-0">
                                <span class="block truncate font-medium text-slate-900">{{ $c['title'] }}</span>
                                <span class="text-xs text-slate-500">
                                    {{ ['direct' => 'Pribadi', 'group' => 'Grup', 'household' => 'Rumah tangga'][$c['type']] ?? '' }}
                                    @if ($c['last_message_at']) · {{ $c['last_message_at']->diffForHumans() }} @endif
                                </span>
                            </span>
                            @if ($c['unread'] > 0)
                                <x-ui.badge color="blue">{{ $c['unread'] }} baru</x-ui.badge>
                            @endif
                        </a>
                    </li>
                @empty
                    <li class="py-4 text-slate-500">Belum ada percakapan.</li>
                @endforelse
            </ul>
        </x-ui.card>

        <div class="space-y-4">
            <x-ui.card title="Percakapan pribadi">
                <form method="POST" action="{{ route('chat.store') }}" class="space-y-3">
                    @csrf
                    <input type="hidden" name="type" value="direct">
                    <x-ui.select name="user_id" label="Dengan" placeholder="Pilih anggota" :options="$others" />
                    <x-ui.button>Mulai</x-ui.button>
                </form>
            </x-ui.card>

            <x-ui.card title="Grup baru">
                <form method="POST" action="{{ route('chat.store') }}" class="space-y-3">
                    @csrf
                    <input type="hidden" name="type" value="group">
                    <x-ui.input name="title" label="Nama grup" maxlength="150" />
                    <fieldset class="space-y-1">
                        <legend class="text-sm font-medium text-slate-700">Anggota</legend>
                        @foreach ($others as $uid => $name)
                            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="members[]" value="{{ $uid }}"> {{ $name }}</label>
                        @endforeach
                    </fieldset>
                    <x-ui.button>Buat grup</x-ui.button>
                </form>
            </x-ui.card>
        </div>
    </div>
</x-layouts.app>
