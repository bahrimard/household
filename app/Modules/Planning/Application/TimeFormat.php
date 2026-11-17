<?php

declare(strict_types=1);

namespace App\Modules\Planning\Application;

use Carbon\CarbonInterface;

/** Format waktu untuk tampilan/notifikasi pada zona waktu penerima. */
final class TimeFormat
{
    public static function when(CarbonInterface $at, string $timezone, bool $allDay = false, ?string $allDayTimezone = null): string
    {
        $local = $at->copy()->setTimezone($allDay ? ($allDayTimezone ?? $timezone) : $timezone);

        return $allDay ? $local->translatedFormat('d M Y') : $local->translatedFormat('d M Y H:i');
    }
}
