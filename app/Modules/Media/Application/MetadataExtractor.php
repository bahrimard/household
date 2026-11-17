<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Media\Domain\ExifSanitizer;
use Carbon\CarbonImmutable;

/** Ekstraksi metadata (PRD §12.3): dimensi citra dan EXIF tersaring. GPS dikonversi ke desimal dan disimpan sengaja. */
final class MetadataExtractor
{
    /**
     * @return array{width: int|null, height: int|null, duration: int|null, exif: array<string, scalar|null>|null, gps: array{lat: float, lng: float}|null, captured_at: CarbonImmutable|null}
     */
    public function extract(string $path, string $mime, string $type): array
    {
        $out = ['width' => null, 'height' => null, 'duration' => null, 'exif' => null, 'gps' => null, 'captured_at' => null];

        if ($type !== 'photo') {
            return $out;
        }

        $size = @getimagesize($path);
        if (is_array($size)) {
            $out['width'] = (int) $size[0];
            $out['height'] = (int) $size[1];
        }

        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path, 'ANY_TAG', false);
            if (is_array($exif)) {
                $clean = ExifSanitizer::whitelist($exif);
                $out['exif'] = $clean === [] ? null : $clean;
                $out['gps'] = ExifSanitizer::gps($exif);
                $taken = $exif['DateTimeOriginal'] ?? null;
                if (is_string($taken) && preg_match('/^\d{4}:\d{2}:\d{2} \d{2}:\d{2}:\d{2}$/', $taken) === 1) {
                    try {
                        $out['captured_at'] = CarbonImmutable::createFromFormat('Y:m:d H:i:s', $taken, 'UTC') ?: null;
                    } catch (\Throwable) {
                        $out['captured_at'] = null;
                    }
                }
            }
        }

        return $out;
    }
}
