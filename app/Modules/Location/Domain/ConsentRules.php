<?php

declare(strict_types=1);

namespace App\Modules\Location\Domain;

use App\Shared\Domain\DomainRuleViolation;
use DateTimeInterface;

/** Aturan inti persetujuan lokasi (PRD §10.2), tanpa ketergantungan framework. */
final class ConsentRules
{
    /** Persetujuan paling lama dapat berlaku satu tahun bila diberi batas waktu. */
    public const MAX_DAYS = 365;

    public const CONTINUOUS = 'continuous';

    /** Pilihan masa berlaku persetujuan (hari). */
    public const DURATION_DAYS = [1, 7, 30, 90, 365];

    /** @return int|null jumlah hari; null = sampai dicabut (pilihan eksplisit) */
    public static function parseDurationDays(mixed $input): ?int
    {
        if ($input === self::CONTINUOUS) {
            return null;
        }
        if (is_numeric($input) && in_array((int) $input, self::DURATION_DAYS, true)) {
            return (int) $input;
        }

        throw new DomainRuleViolation('Pilih masa berlaku persetujuan yang tersedia atau "sampai saya cabut".', 'duration');
    }

    /** @return array<int|string, string> */
    public static function durationOptions(): array
    {
        $options = [];
        foreach (self::DURATION_DAYS as $d) {
            $options[(string) $d] = $d === 1 ? '24 jam' : $d.' hari';
        }
        $options[self::CONTINUOUS] = 'Sampai saya cabut';

        return $options;
    }

    /** Izin aktif = tidak dicabut dan belum kedaluwarsa. Dievaluasi pada setiap permintaan. */
    public static function isActive(?DateTimeInterface $revokedAt, ?DateTimeInterface $expiresAt, DateTimeInterface $now): bool
    {
        if ($revokedAt !== null) {
            return false;
        }

        return $expiresAt === null || $expiresAt > $now;
    }

    public static function assertExplicitConsent(bool $accepted): void
    {
        if (! $accepted) {
            throw new DomainRuleViolation('Persetujuan eksplisit diperlukan sebelum lokasi dapat dibagikan.', 'consent');
        }
    }

    public static function assertDistinctPeople(string $subjectUserId, string $viewerUserId): void
    {
        if ($subjectUserId === $viewerUserId) {
            throw new DomainRuleViolation('Anda tidak perlu memberi izin kepada diri sendiri.', 'viewer_user_id');
        }
    }

    public static function assertExpiry(?DateTimeInterface $expiresAt, DateTimeInterface $now): void
    {
        if ($expiresAt === null) {
            return; // berlaku sampai dicabut: pilihan eksplisit pemilik lokasi
        }
        if ($expiresAt <= $now) {
            throw new DomainRuleViolation('Batas waktu persetujuan harus di masa depan.', 'expires_at');
        }
        $max = (new \DateTimeImmutable('@'.$now->getTimestamp()))->modify('+'.self::MAX_DAYS.' days');
        if ($expiresAt > $max) {
            throw new DomainRuleViolation('Persetujuan berbatas waktu paling lama '.self::MAX_DAYS.' hari.', 'expires_at');
        }
    }

    /**
     * @param  list<string>  $scopes
     * @return list<LocationScope>
     */
    public static function parseScopes(array $scopes): array
    {
        $out = [];
        foreach ($scopes as $scope) {
            $parsed = LocationScope::tryFrom((string) $scope);
            if ($parsed === null) {
                throw new DomainRuleViolation('Cakupan izin tidak dikenal.', 'scopes');
            }
            $out[$parsed->value] = $parsed;
        }
        if ($out === []) {
            throw new DomainRuleViolation('Pilih minimal satu cakupan izin.', 'scopes');
        }

        return array_values($out);
    }
}
