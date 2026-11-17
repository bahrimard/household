<?php

declare(strict_types=1);

namespace App\Modules\Location\Domain;

use App\Shared\Domain\DomainRuleViolation;

/** Durasi sesi berbagi: pilihan eksplisit berbatas waktu, atau "terus-menerus" (juga pilihan eksplisit). */
final class ShareDuration
{
    public const CONTINUOUS = 'continuous';

    /** Menit yang boleh dipilih. */
    public const MINUTES = [15, 30, 60, 120, 240, 480, 720, 1440];

    /** @return int|null menit; null = terus-menerus sampai dihentikan */
    public static function parse(mixed $input): ?int
    {
        if ($input === self::CONTINUOUS) {
            return null;
        }
        if (is_numeric($input) && in_array((int) $input, self::MINUTES, true)) {
            return (int) $input;
        }

        throw new DomainRuleViolation('Pilih durasi berbagi lokasi yang tersedia atau "terus-menerus".', 'duration');
    }

    /** @return array<int|string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (self::MINUTES as $m) {
            $options[(string) $m] = $m >= 60 ? ($m / 60).' jam' : $m.' menit';
        }
        $options[self::CONTINUOUS] = 'Terus-menerus (sampai saya hentikan)';

        return $options;
    }
}
