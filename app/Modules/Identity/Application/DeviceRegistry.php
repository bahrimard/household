<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;

final class DeviceRegistry
{
    public const COOKIE = 'hh_device';

    public function __construct(private readonly Auditor $auditor) {}

    /** Daftarkan/perbarui perangkat untuk request ini. Mengembalikan null bila perangkat sudah dicabut. */
    public function touch(User $user, Request $request, ?string $deviceId = null): ?Device
    {
        $deviceId ??= (string) $request->cookie(self::COOKIE);
        $device = $deviceId !== '' && preg_match('/^[0-9a-f-]{36}$/i', $deviceId)
            ? Device::query()->where('user_id', $user->id)->find($deviceId)
            : null;

        if ($device?->isRevoked()) {
            return null;
        }

        if ($device === null) {
            $device = Device::query()->create([
                'user_id' => $user->id,
                'name' => $this->describe($request),
                'platform' => $this->platform($request),
                'last_ip' => $request->ip(),
                'last_seen_at' => now(),
            ]);
        } elseif ($device->last_seen_at === null || $device->last_seen_at->lt(now()->subMinutes(5))) {
            $device->forceFill(['last_seen_at' => now(), 'last_ip' => $request->ip()])->save();
        }

        return $device;
    }

    public function revoke(User $user, string $deviceId): void
    {
        $device = Device::query()->where('user_id', $user->id)->findOrFail($deviceId);
        $device->forceFill(['revoked_at' => now()])->save();
        $user->tokens()->where('name', 'device:'.$device->id)->delete();
        $this->auditor->record('device.revoked', null, 'device', $device->id, [], $user->id);
    }

    /** Cabut semua perangkat lain selain yang sedang dipakai (mis. setelah ganti kata sandi). */
    public function revokeOthers(User $user, ?string $currentDeviceId): void
    {
        Device::query()->where('user_id', $user->id)->whereNull('revoked_at')
            ->when($currentDeviceId, fn ($q) => $q->where('id', '!=', $currentDeviceId))
            ->get()->each(fn (Device $d) => $this->revoke($user, $d->id));
    }

    private function platform(Request $request): string
    {
        $ua = (string) $request->userAgent();

        return match (true) {
            (bool) preg_match('/Android/i', $ua) => 'Android',
            (bool) preg_match('/iPhone|iPad|iOS/i', $ua) => 'iOS',
            (bool) preg_match('/Windows/i', $ua) => 'Windows',
            (bool) preg_match('/Mac OS|Macintosh/i', $ua) => 'macOS',
            (bool) preg_match('/Linux/i', $ua) => 'Linux',
            default => 'Tidak diketahui',
        };
    }

    private function describe(Request $request): string
    {
        $ua = (string) $request->userAgent();
        $browser = match (true) {
            (bool) preg_match('/Edg\//', $ua) => 'Edge',
            (bool) preg_match('/Firefox\//', $ua) => 'Firefox',
            (bool) preg_match('/Chrome\//', $ua) => 'Chrome',
            (bool) preg_match('/Safari\//', $ua) => 'Safari',
            default => 'Peramban',
        };

        return $browser.' di '.$this->platform($request);
    }
}
