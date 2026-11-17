<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laba Rugi</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #0f172a; }
        h1 { font-size: 16px; margin: 0 0 2px; } h2 { font-size: 12px; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; } td { padding: 3px 4px; border-bottom: 1px solid #e2e8f0; }
        .r { text-align: right; } .b { font-weight: bold; } .muted { color: #64748b; }
    </style>
</head>
<body>
    @php($cur = $household->baseCurrency ?? 'IDR')
    <h1>Laporan Laba Rugi{{ $household ? ' · '.$household->name : '' }}</h1>
    <p class="muted">Periode {{ \App\Shared\Support\Format::date($period->from) }} s.d. {{ \App\Shared\Support\Format::date($period->to) }} · {{ $cur }}</p>
    @foreach ([['Pendapatan', 'income', 'total_income'], ['Beban', 'expenses', 'total_expenses']] as [$label, $key, $totalKey])
        <h2>{{ $label }}</h2>
        <table>
            @foreach ($is[$key] as $r)
                <tr><td style="padding-left: {{ 4 + $r['depth'] * 12 }}px" @class(['b' => $r['has_children']])>{{ $r['code'] }} {{ $r['name'] }}</td><td class="r">{{ \App\Shared\Support\Format::money($r['total'], $cur) }}</td></tr>
            @endforeach
            <tr class="b"><td>Total {{ strtolower($label) }}</td><td class="r">{{ \App\Shared\Support\Format::money($is[$totalKey], $cur) }}</td></tr>
        </table>
    @endforeach
    <p class="b">Laba/rugi bersih: {{ \App\Shared\Support\Format::money($is['net'], $cur) }}</p>
</body>
</html>
