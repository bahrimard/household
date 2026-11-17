<?php

declare(strict_types=1);

namespace App\Modules\Media\Domain;

/** Menyaring data EXIF: hanya daftar putih tanpa GPS yang disimpan di kolom exif; GPS dikonversi ke desimal terpisah. */
final class ExifSanitizer
{
    private const WHITELIST = ['Make', 'Model', 'DateTimeOriginal', 'ExposureTime', 'FNumber', 'ISOSpeedRatings', 'FocalLength', 'Orientation', 'Software'];

    /**
     * @param  array<string, mixed>  $exif
     * @return array<string, scalar|null>
     */
    public static function whitelist(array $exif): array
    {
        $out = [];
        foreach (self::WHITELIST as $key) {
            if (isset($exif[$key]) && (is_scalar($exif[$key]))) {
                $value = is_string($exif[$key]) ? trim(preg_replace('/[^\P{C}\n]+/u', '', $exif[$key]) ?? '') : $exif[$key];
                $out[$key] = is_string($value) ? mb_substr($value, 0, 120) : $value;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $exif
     * @return array{lat: float, lng: float}|null
     */
    public static function gps(array $exif): ?array
    {
        if (! isset($exif['GPSLatitude'], $exif['GPSLatitudeRef'], $exif['GPSLongitude'], $exif['GPSLongitudeRef'])
            || ! is_array($exif['GPSLatitude']) || ! is_array($exif['GPSLongitude'])) {
            return null;
        }
        $lat = self::toDecimal($exif['GPSLatitude'], (string) $exif['GPSLatitudeRef']);
        $lng = self::toDecimal($exif['GPSLongitude'], (string) $exif['GPSLongitudeRef']);
        if ($lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180) {
            return null;
        }

        return ['lat' => $lat, 'lng' => $lng];
    }

    /** @param  array<int, mixed>  $parts  [derajat, menit, detik] sebagai pecahan "a/b" */
    public static function toDecimal(array $parts, string $ref): ?float
    {
        if (count($parts) < 3) {
            return null;
        }
        $v = array_map(self::fraction(...), array_slice(array_values($parts), 0, 3));
        if (in_array(null, $v, true)) {
            return null;
        }
        $value = $v[0] + $v[1] / 60 + $v[2] / 3600;

        return in_array(strtoupper($ref), ['S', 'W'], true) ? -$value : $value;
    }

    private static function fraction(mixed $f): ?float
    {
        if (is_numeric($f)) {
            return (float) $f;
        }
        if (is_string($f) && preg_match('#^(\d+)/(\d+)$#', $f, $m) === 1 && (int) $m[2] !== 0) {
            return (int) $m[1] / (int) $m[2];
        }

        return null;
    }
}
