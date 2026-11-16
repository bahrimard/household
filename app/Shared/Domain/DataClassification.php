<?php

declare(strict_types=1);

namespace App\Shared\Domain;

/**
 * Klasifikasi data (PRD §2.2, §8.3, §16.2).
 * - Shared: terlihat oleh anggota rumah tangga yang punya izin modulnya.
 * - Restricted: data keuangan; butuh izin modul eksplisit.
 * - Private: hanya pemilik (person) kecuali dibagikan secara eksplisit.
 * - HighlySensitive: seperti Private, plus tidak pernah diwarisi peran rumah tangga (wasiat, catatan rahasia, lokasi presisi).
 */
enum DataClassification: string
{
    case Shared = 'shared';
    case Restricted = 'restricted';
    case Private = 'private';
    case HighlySensitive = 'highly_sensitive';

    public function isOwnerOnly(): bool
    {
        return $this === self::Private || $this === self::HighlySensitive;
    }
}
