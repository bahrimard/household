@php
    $kinds = \App\Modules\Media\Models\ActivityRecord::KINDS;
    $statuses = \App\Modules\Media\Models\ActivityRecord::STATUSES;
    $typeLabels = ['photo' => 'Foto', 'video' => 'Video', 'audio' => 'Audio', 'document' => 'Dokumen', 'other' => 'Lainnya'];
    $period = $activity->starts_on->translatedFormat('d F Y').($activity->ends_on && ! $activity->ends_on->equalTo($activity->starts_on) ? ' – '.$activity->ends_on->translatedFormat('d F Y') : '');
@endphp
<div class="activity-report [&_h2]:mt-5 [&_h2]:text-base [&_h2]:font-semibold [&_table]:w-full [&_th]:text-left [&_td]:py-1 [&_th]:py-1 text-sm">
    <h2>Ringkasan</h2>
    <p><strong>{{ $activity->title }}</strong> · {{ $kinds[$activity->kind] ?? $activity->kind }} · {{ $statuses[$activity->status] ?? $activity->status }}</p>
    <p>{{ $period }}</p>
    @if ($activity->description)<p style="white-space: pre-line">{{ $activity->description }}</p>@endif
    @if ($event)
        <p>Acara kalender: {{ $event->title }} ({{ $event->startsAt->translatedFormat('d M Y H:i') }} UTC)@if ($event->location), {{ $event->location }}@endif</p>
    @endif

    <h2>Peserta ({{ count($participants) }})</h2>
    @if ($participants === [])<p>Belum ada peserta.</p>@else<ul>@foreach ($participants as $name)<li>{{ $name }}</li>@endforeach</ul>@endif

    <h2>Pengeluaran</h2>
    @if ($expensesRestricted)
        <p>Rincian pengeluaran hanya terlihat bagi anggota yang berizin melihat keuangan rumah tangga.</p>
    @elseif (! $expensesAvailable)
        <p>Integrasi pengeluaran belum aktif.</p>
    @elseif ($expenses === [])
        <p>Belum ada pengeluaran yang ditautkan.</p>
    @else
        <table>
            <thead><tr><th scope="col">Tanggal</th><th scope="col">Keterangan</th><th scope="col">Akun</th><th scope="col" style="text-align:right">Jumlah</th></tr></thead>
            <tbody>
            @foreach ($expenses as $e)
                <tr><td>{{ $e->date }}</td><td>{{ $e->description }}</td><td>{{ $e->accountName ?? '—' }}</td><td style="text-align:right">{{ \App\Shared\Support\Format::money($e->amount, $e->currency) }}</td></tr>
            @endforeach
            </tbody>
            <tfoot>
            @foreach ($expenseTotals as $currency => $total)
                <tr><th colspan="3">Total ({{ $currency }})</th><th style="text-align:right">{{ \App\Shared\Support\Format::money($total, $currency) }}</th></tr>
            @endforeach
            </tfoot>
        </table>
    @endif

    <h2>Media ({{ count($media) }})</h2>
    @if ($mediaCounts !== [])
        <p>@foreach ($mediaCounts as $type => $n){{ $typeLabels[$type] ?? $type }}: {{ $n }}@if (! $loop->last) · @endif @endforeach</p>
        <ul>@foreach ($media as $m)<li>{{ $m->original_name }} ({{ $m->takenAt()->translatedFormat('d M Y') }})</li>@endforeach</ul>
    @else
        <p>Belum ada media.</p>
    @endif
    @if ($hiddenMedia > 0)<p style="color:#64748b">{{ $hiddenMedia }} media lain bersifat privat dan tidak ditampilkan.</p>@endif
    @if ($links !== [])
        <p>Tautan: @foreach ($links as $l){{ $l['title'] }}@if ($l['url']) ({{ $l['url'] }})@endif @if (! $loop->last), @endif @endforeach</p>
    @endif

    <h2>Tempat</h2>
    @if ($places === [])<p>Belum ada tempat.</p>@else
        <ul>@foreach ($places as $p)<li>{{ $p['name'] }}@if ($p['lat'] !== null && $p['lng'] !== null) ({{ $p['lat'] }}, {{ $p['lng'] }})@endif</li>@endforeach</ul>
    @endif

    <h2>Linimasa</h2>
    <ul>@foreach ($timeline as $t)<li>{{ $t['date'] }} · {{ $t['label'] }}</li>@endforeach</ul>

    <p style="margin-top:16px;color:#64748b;font-size:11px">Dibuat {{ $generatedAt->translatedFormat('d F Y H:i') }} UTC</p>
</div>
