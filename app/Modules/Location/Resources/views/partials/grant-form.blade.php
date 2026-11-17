@if (count($candidates) === 0)
    <p class="text-sm text-slate-500">Belum ada anggota lain di rumah tangga ini.</p>
@else
    <form method="POST" action="{{ route('location.consents.store') }}" class="space-y-3">
        @csrf
        @if ($subjectId !== null)<input type="hidden" name="subject_user_id" value="{{ $subjectId }}">@endif
        <div class="space-y-1">
            <label for="viewer-{{ $suffix }}" class="block text-sm font-medium text-slate-700">Penerima</label>
            <select id="viewer-{{ $suffix }}" name="viewer_user_id" required class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
                @foreach ($candidates as $uid => $name)<option value="{{ $uid }}">{{ $name }}</option>@endforeach
            </select>
        </div>
        <fieldset class="space-y-1">
            <legend class="text-sm font-medium text-slate-700">Cakupan</legend>
            @foreach ($scopes as $scope)
                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" name="scopes[]" value="{{ $scope->value }}" class="mt-1 rounded border-slate-300" @checked($scope->value === 'live')>
                    <span><strong>{{ $scope->label() }}</strong>: {{ $scope->description() }}</span>
                </label>
            @endforeach
        </fieldset>
        <div class="space-y-1">
            <label for="duration-{{ $suffix }}" class="block text-sm font-medium text-slate-700">Masa berlaku</label>
            <select id="duration-{{ $suffix }}" name="duration" class="block w-full rounded-lg border-slate-300 text-sm shadow-sm">
                @foreach ($consentDurations as $value => $label)<option value="{{ $value }}" @selected($value === '7')>{{ $label }}</option>@endforeach
            </select>
        </div>
        <label class="flex items-start gap-2 rounded-lg bg-slate-50 p-3 text-sm">
            <input type="checkbox" name="consent" value="1" class="mt-1 rounded border-slate-300" required>
            <span>{{ $consentText }}</span>
        </label>
        <x-ui.button>Simpan persetujuan</x-ui.button>
    </form>
@endif
