<?php

declare(strict_types=1);

namespace App\Modules\Location\Domain;

use App\Shared\Domain\DomainRuleViolation;
use DateTimeImmutable;

/** Aturan retensi rekaman lokasi: jumlah hari simpan yang dapat diatur per pengguna. */
final class RetentionPolicy
{
    public const DEFAULT_DAYS = 30;

    public const MIN_DAYS = 1;

    public const MAX_DAYS = 365;

    public static function validate(mixed $days): int
    {
        if (! is_numeric($days) || (int) $days != $days || (int) $days < self::MIN_DAYS || (int) $days > self::MAX_DAYS) {
            throw new DomainRuleViolation('Masa simpan harus antara '.self::MIN_DAYS.' dan '.self::MAX_DAYS.' hari.', 'retention_days');
        }

        return (int) $days;
    }

    public static function cutoff(DateTimeImmutable $now, int $days): DateTimeImmutable
    {
        return $now->modify("-{$days} days");
    }
}
