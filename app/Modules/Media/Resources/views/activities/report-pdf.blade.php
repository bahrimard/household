<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan aktivitas: {{ $activity->title }}</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #0f172a; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        h2 { font-size: 13px; margin: 16px 0 4px; border-bottom: 1px solid #cbd5e1; padding-bottom: 2px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 3px 4px; border-bottom: 1px solid #e2e8f0; text-align: left; }
        ul { margin: 2px 0; padding-left: 16px; }
    </style>
</head>
<body>
    <h1>Laporan aktivitas</h1>
    @include('media::activities._body')
</body>
</html>
