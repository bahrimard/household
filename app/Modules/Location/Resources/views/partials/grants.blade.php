@php($tz = auth()->user()->timezone)
<ul class="divide-y divide-slate-100 text-sm">
    @forelse ($grants as $grant)
        @php($expired = $grant->expires_at !== null && $grant->expires_at->isPast())
        @php($locked = $grant->guardian_managed && $subjectId === $userId && $myRole === 'child')
        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
            <div>
                <span class="font-medium">{{ $members[$grant->viewer_user_id] ?? 'Anggota' }}</span>
                <x-ui.badge color="blue">{{ \App\Modules\Location\Domain\LocationScope::from($grant->scope)->label() }}</x-ui.badge>
                @if ($expired)
                    <x-ui.badge color="red">kedaluwarsa</x-ui.badge>
                @elseif ($grant->expires_at)
                    <span class="text-slate-500">sampai {{ $grant->expires_at->timezone($tz)->translatedFormat('d M Y H:i') }}</span>
                @else
                    <span class="text-slate-500">sampai dicabut</span>
                @endif
                @if ($grant->guardian_managed)<x-ui.badge color="amber">diatur wali</x-ui.badge>@endif
            </div>
            @if ($locked)
                <span class="text-xs text-slate-500">Dicabut oleh wali</span>
            @else
                <form method="POST" action="{{ route('location.consents.revoke', $grant->id) }}">
                    @csrf @method('DELETE')
                    <button class="text-red-700 hover:underline" aria-label="Cabut izin {{ $members[$grant->viewer_user_id] ?? 'anggota' }}">Cabut</button>
                </form>
            @endif
        </li>
    @empty
        <li class="py-2 text-slate-500">Belum ada izin aktif.</li>
    @endforelse
</ul>
