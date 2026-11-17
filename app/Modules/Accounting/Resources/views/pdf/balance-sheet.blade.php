<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Neraca</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #0f172a; }
        h1 { font-size: 16px; margin: 0 0 2px; } h2 { font-size: 12px; margin: 14px 0 4px; }
        table { width: 100%; border-collapse: collapse; } td { padding: 3px 4px; border-bottom: 1px solid #e2e8f0; }
        .r { text-align: right; } .b { font-weight: bold; } .muted { color: #64748b; }
    </style>
</head>
<body>
    <h1>Neraca{{ $household ? ' · '.$household->name : '' }}</h1>
    <p class="muted">Per {{ \App\Shared\Support\Format::date($asOf) }} · {{ $household->baseCurrency ?? 'IDR' }}</p>
    @php($cur = $household->baseCurrency ?? 'IDR')
    @foreach ([['Aset', 'assets', 'total_assets'], ['Kewajiban', 'liabilities', 'total_liabilities']] as [$label, $key, $totalKey])
        <h2>{{ $label }}</h2>
        <table>
            @foreach ($bs[$key] as $r)
                <tr><td style="padding-left: {{ 4 + $r['depth'] * 12 }}px" @class(['b' => $r['has_children']])>{{ $r['code'] }} {{ $r['name'] }}</td><td class="r">{{ \App\Shared\Support\Format::money($r['total'], $cur) }}</td></tr>
            @endforeach
            <tr class="b"><td>Total {{ strtolower($label) }}</td><td class="r">{{ \App\Shared\Support\Format::money($bs[$totalKey], $cur) }}</td></tr>
        </table>
    @endforeach
    <h2>Ekuitas</h2>
    <table>
        @foreach ($bs['equity'] as $r)
            <tr><td style="padding-left: {{ 4 + $r['depth'] * 12 }}px">{{ $r['code'] }} {{ $r['name'] }}</td><td class="r">{{ \App\Shared\Support\Format::money($r['total'], $cur) }}</td></tr>
        @endforeach
        <tr><td>Laba berjalan</td><td class="r">{{ \App\Shared\Support\Format::money($bs['current_earnings'], $cur) }}</td></tr>
        <tr class="b"><td>Total ekuitas</td><td class="r">{{ \App\Shared\Support\Format::money($bs['total_equity'], $cur) }}</td></tr>
    </table>
    <p class="b">Kekayaan bersih: {{ \App\Shared\Support\Format::money($bs['net_worth'], $cur) }}</p>
</body>
</html>
