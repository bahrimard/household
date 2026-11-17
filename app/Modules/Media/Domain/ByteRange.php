<?php

declare(strict_types=1);

namespace App\Modules\Media\Domain;

/** Parser header HTTP Range satu-rentang untuk streaming video/audio (RFC 9110). */
final readonly class ByteRange
{
    public function __construct(public int $start, public int $end) {}

    public function length(): int
    {
        return $this->end - $this->start + 1;
    }

    /**
     * @return self|null|false self = rentang valid; null = abaikan (kirim penuh); false = tidak dapat dipenuhi (416)
     */
    public static function parse(?string $header, int $size): self|null|false
    {
        if ($header === null || $header === '' || ! str_starts_with(strtolower($header), 'bytes=')) {
            return null;
        }
        $spec = trim(substr($header, 6));
        if (str_contains($spec, ',')) {
            return null; // multi-rentang tidak didukung: kirim penuh
        }
        if (preg_match('/^(\d*)-(\d*)$/', $spec, $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($size <= 0) {
            return false;
        }

        if ($m[1] === '') {
            $suffix = (int) $m[2];
            if ($suffix <= 0) {
                return false;
            }
            $start = max(0, $size - $suffix);

            return new self($start, $size - 1);
        }

        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($start >= $size || $end < $start) {
            return false;
        }

        return new self($start, $end);
    }
}
