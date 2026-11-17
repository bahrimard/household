<?php

declare(strict_types=1);

namespace App\Modules\Communication\Domain;

use App\Shared\Domain\DomainRuleViolation;
use DateTimeImmutable;

/** Aturan catatan rahasia: berbagi selalu sementara, passcode kedua minimal 6 karakter. */
final class NoteRules
{
    public const MIN_SHARE_MINUTES = 15;

    public const MAX_SHARE_DAYS = 90;

    public const DEFAULT_SHARE_DAYS = 7;

    public const MIN_PASSCODE_LENGTH = 6;

    /** Masa berlaku sesi buka-kunci passcode (menit). */
    public const UNLOCK_MINUTES = 15;

    public static function assertShareExpiry(DateTimeImmutable $now, DateTimeImmutable $expiresAt): void
    {
        $min = $now->modify('+'.self::MIN_SHARE_MINUTES.' minutes');
        $max = $now->modify('+'.self::MAX_SHARE_DAYS.' days');
        if ($expiresAt < $min) {
            throw new DomainRuleViolation('Masa berlaku berbagi minimal '.self::MIN_SHARE_MINUTES.' menit.', 'expires_at');
        }
        if ($expiresAt > $max) {
            throw new DomainRuleViolation('Masa berlaku berbagi maksimal '.self::MAX_SHARE_DAYS.' hari.', 'expires_at');
        }
    }

    public static function assertPasscode(string $passcode): void
    {
        if (mb_strlen($passcode) < self::MIN_PASSCODE_LENGTH) {
            throw new DomainRuleViolation('Passcode minimal '.self::MIN_PASSCODE_LENGTH.' karakter.', 'passcode');
        }
    }
}
