<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Register aset</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #0f172a; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; } th, td { padding: 3px 4px; border-bottom: 1px solid #e2e8f0; text-align: left; }
        th { background: #f1f5f9; } .r { text-align: right; } .b { font-weight: bold; } .muted { color: #64748b; }
    </style>
</head>
<body>
    @php($cur = $household->baseCurrency ?? 'IDR')
    <h1>Register aset{{ $household ? ' · '.$household->name : '' }}</h1>
    <p class="muted">Per {{ \App\Shared\Support\Format::date($asOf) }} · {{ $cur }} · Nilai buku adalah angka akuntansi, bukan harga pasar.</p>
    <table>
        <thead><tr><th>Aset</th><th>Kategori</th><th>Diperoleh</th><th class="r">Biaya</th><th class="r">Akumulasi</th><th class="r">Nilai buku</th><th>Status</th></tr></thead>
        <tbody>
            @foreach ($rows as $r)
                <tr><td>{{ $r['name'] }}</td><td>{{ $r['category'] }}</td><td>{{ \App\Shared\Support\Format::date($r['acquisition_date']) }}</td><td class="r">{{ \App\Shared\Support\Format::money($r['acquisition_cost'], $cur) }}</td><td class="r">{{ \App\Shared\Support\Format::money($r['accumulated'], $cur) }}</td><td class="r">{{ \App\Shared\Support\Format::money($r['book_value'], $cur) }}</td><td>{{ $r['status'] }}</td></tr>
            @endforeach
            <tr class="b"><td colspan="3">Total aset aktif ({{ $summary['count'] }})</td><td class="r">{{ \App\Shared\Support\Format::money($summary['total_cost'], $cur) }}</td><td class="r">{{ \App\Shared\Support\Format::money($summary['total_accumulated'], $cur) }}</td><td class="r">{{ \App\Shared\Support\Format::money($summary['total_book_value'], $cur) }}</td><td></td></tr>
        </tbody>
    </table>
</body>
</html>
