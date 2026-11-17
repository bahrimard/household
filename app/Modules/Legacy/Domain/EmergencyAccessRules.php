<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Domain;

use App\Shared\Domain\DomainRuleViolation;
use DateTimeImmutable;

/**
 * Aturan akses darurat (PRD §9.3): permintaan → masa tunggu → persetujuan (otomatis atau oleh pemilik)
 * → akses BACA sementara. Pemilik dapat menolak selama permintaan masih menunggu.
 */
final class EmergencyAccessRules
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const POLICY_AUTO = 'auto_after_wait';

    public const POLICY_MANUAL = 'manual_approval';

    public const ROLES = ['trustee', 'executor', 'emergency'];

    public const SCOPES = ['all', 'documents', 'wills'];

    /** Permintaan manual yang tak diputuskan pemilik kedaluwarsa setelah sekian hari melewati masa tunggu. */
    public const MANUAL_PENDING_TTL_DAYS = 30;

    public static function waitUntil(DateTimeImmutable $requestedAt, int $waitingPeriodDays): DateTimeImmutable
    {
        return $requestedAt->modify('+'.$waitingPeriodDays.' days');
    }

    public static function accessExpiry(DateTimeImmutable $approvedAt, int $accessDays): DateTimeImmutable
    {
        return $approvedAt->modify('+'.$accessDays.' days');
    }

    /** Layak disetujui otomatis oleh sistem? */
    public static function isDueForAutoApproval(string $status, string $policy, DateTimeImmutable $waitUntil, DateTimeImmutable $now): bool
    {
        return $status === self::PENDING && $policy === self::POLICY_AUTO && $now >= $waitUntil;
    }

    public static function isManualRequestStale(string $status, string $policy, DateTimeImmutable $waitUntil, DateTimeImmutable $now): bool
    {
        return $status === self::PENDING && $policy === self::POLICY_MANUAL
            && $now >= $waitUntil->modify('+'.self::MANUAL_PENDING_TTL_DAYS.' days');
    }

    public static function isAccessExpired(string $status, ?DateTimeImmutable $accessExpiresAt, DateTimeImmutable $now): bool
    {
        return $status === self::APPROVED && $accessExpiresAt !== null && $now >= $accessExpiresAt;
    }

    /** Hanya permintaan yang masih menunggu yang dapat ditolak/dibatalkan/disetujui lebih awal. */
    public static function assertPending(string $status): void
    {
        if ($status !== self::PENDING) {
            throw new DomainRuleViolation('Permintaan ini sudah diputuskan.');
        }
    }

    public static function assertContactSettings(string $role, string $policy, int $waitingDays, int $accessDays, string $scope): void
    {
        if (! in_array($role, self::ROLES, true)) {
            throw new DomainRuleViolation('Peran kontak tidak valid.', 'role');
        }
        if (! in_array($policy, [self::POLICY_AUTO, self::POLICY_MANUAL], true)) {
            throw new DomainRuleViolation('Kebijakan aktivasi tidak valid.', 'activation_policy');
        }
        if ($waitingDays < 1 || $waitingDays > 90) {
            throw new DomainRuleViolation('Masa tunggu harus 1 sampai 90 hari.', 'waiting_period_days');
        }
        if ($accessDays < 1 || $accessDays > 365) {
            throw new DomainRuleViolation('Lama akses harus 1 sampai 365 hari.', 'access_days');
        }
        if (! in_array($scope, self::SCOPES, true)) {
            throw new DomainRuleViolation('Cakupan tidak valid.', 'scope');
        }
    }

    /** Cakupan permintaan tidak boleh melebihi cakupan yang diizinkan kontak. */
    public static function resolveScope(string $contactScope, ?string $requested): string
    {
        $requested = $requested === null || $requested === '' ? $contactScope : $requested;
        if (! in_array($requested, self::SCOPES, true)) {
            throw new DomainRuleViolation('Cakupan tidak valid.', 'scope');
        }
        if ($contactScope !== 'all' && $requested !== $contactScope) {
            throw new DomainRuleViolation('Cakupan melebihi yang diizinkan pemilik untuk kontak ini.', 'scope');
        }

        return $requested;
    }
}
