{{-- Pemilih rentang: harian/mingguan/bulanan/tahunan/kustom. Variabel: $period (ReportPeriod), $action (URL) --}}
<form method="GET" action="{{ $action }}" class="flex flex-wrap items-end gap-2 text-sm" x-data="{ view: '{{ $period->view }}' }">
    <div>
        <label for="view" class="block text-xs text-slate-500">Tampilan</label>
        <select id="view" name="view" x-model="view" class="rounded-lg border-slate-300 text-sm">
            @foreach (['daily' => 'Harian', 'weekly' => 'Mingguan', 'monthly' => 'Bulanan', 'yearly' => 'Tahunan', 'custom' => 'Kustom'] as $v => $l)
                <option value="{{ $v }}">{{ $l }}</option>
            @endforeach
        </select>
    </div>
    <div x-show="view !== 'custom'">
        <label for="date" class="block text-xs text-slate-500">Tanggal acuan</label>
        <input id="date" type="date" name="date" value="{{ $period->from }}" class="rounded-lg border-slate-300 text-sm">
    </div>
    <div x-show="view === 'custom'" x-cloak>
        <label for="from" class="block text-xs text-slate-500">Dari</label>
        <input id="from" type="date" name="from" value="{{ $period->from }}" class="rounded-lg border-slate-300 text-sm">
    </div>
    <div x-show="view === 'custom'" x-cloak>
        <label for="to" class="block text-xs text-slate-500">Sampai</label>
        <input id="to" type="date" name="to" value="{{ $period->to }}" class="rounded-lg border-slate-300 text-sm">
    </div>
    <x-ui.button variant="secondary">Terapkan</x-ui.button>
    <span class="text-slate-500">{{ $period->label }}</span>
</form>
