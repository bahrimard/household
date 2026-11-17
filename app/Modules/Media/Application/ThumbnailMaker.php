<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

/** Pembuat thumbnail JPEG (GD). Melewati citra yang terlalu besar agar memori terjaga; kegagalan tidak menggagalkan unggahan. */
final class ThumbnailMaker
{
    private const MAX_EDGE = 480;

    private const MAX_PIXELS = 36_000_000;

    public function make(string $path, string $mime): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            return null;
        }
        $info = @getimagesize($path);
        if (! is_array($info) || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            return null;
        }

        $data = @file_get_contents($path);
        $src = $data === false ? false : @imagecreatefromstring($data);
        if ($src === false) {
            return null;
        }

        [$w, $h] = [$info[0], $info[1]];
        $scale = min(1.0, self::MAX_EDGE / max($w, $h));
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($tw, $th);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $tw, $th, (int) $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);

        ob_start();
        imagejpeg($dst, null, 80);
        $bytes = (string) ob_get_clean();
        unset($src, $dst);

        return $bytes === '' ? null : $bytes;
    }
}
