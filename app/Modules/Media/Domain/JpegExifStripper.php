<?php

declare(strict_types=1);

namespace App\Modules\Media\Domain;

/**
 * Membuang segmen EXIF (APP1 "Exif") dari JPEG tanpa re-encode (tanpa kehilangan kualitas), sehingga koordinat GPS
 * dan metadata kamera tidak terbawa ke penonton selain pemilik. Segmen lain (termasuk ICC) dipertahankan.
 */
final class JpegExifStripper
{
    public static function strip(string $jpeg): string
    {
        $len = strlen($jpeg);
        if ($len < 4 || $jpeg[0] !== "\xFF" || $jpeg[1] !== "\xD8") {
            return $jpeg; // bukan JPEG
        }

        $out = "\xFF\xD8";
        $pos = 2;
        while ($pos + 4 <= $len) {
            if ($jpeg[$pos] !== "\xFF") {
                break;
            }
            $marker = ord($jpeg[$pos + 1]);
            if ($marker === 0xFF) { // padding
                $out .= "\xFF";
                $pos++;

                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) { // SOS / EOI: sisanya data citra
                break;
            }
            $segLen = (ord($jpeg[$pos + 2]) << 8) | ord($jpeg[$pos + 3]);
            if ($segLen < 2 || $pos + 2 + $segLen > $len) {
                return $jpeg; // struktur rusak: kembalikan apa adanya
            }
            $isExif = $marker === 0xE1 && substr($jpeg, $pos + 4, 6) === "Exif\0\0";
            if (! $isExif) {
                $out .= substr($jpeg, $pos, 2 + $segLen);
            }
            $pos += 2 + $segLen;
        }

        return $out.substr($jpeg, $pos);
    }

    public static function hasExif(string $jpeg): bool
    {
        return self::strip($jpeg) !== $jpeg;
    }
}
