<!doctype html>
<html lang="id">
<body style="font-family: system-ui, sans-serif; color: #0f172a;">
<p>Halo,</p>
<p>Anda diundang untuk bergabung ke rumah tangga <strong>{{ $householdName }}</strong> di {{ config('app.name') }}.</p>
<p><a href="{{ $acceptUrl }}" style="background:#0f766e;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;">Lihat undangan</a></p>
<p>Tautan berlaku sampai {{ $expiresAt->translatedFormat('d M Y H:i') }}. Jika Anda tidak merasa mengenal pengundang, abaikan email ini.</p>
</body>
</html>
