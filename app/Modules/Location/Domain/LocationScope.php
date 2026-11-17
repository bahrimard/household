<?php

declare(strict_types=1);

namespace App\Modules\Location\Domain;

/** Cakupan persetujuan. Tiap cakupan berdiri sendiri: izin `history` tidak otomatis memberi `live`, dan sebaliknya. */
enum LocationScope: string
{
    case Live = 'live';
    case History = 'history';
    case Emergency = 'emergency';

    public function label(): string
    {
        return match ($this) {
            self::Live => 'Lokasi langsung',
            self::History => 'Riwayat lokasi',
            self::Emergency => 'Darurat (SOS)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Live => 'Melihat posisi terakhir saat Anda sedang berbagi lokasi.',
            self::History => 'Melihat riwayat titik lokasi yang tersimpan.',
            self::Emergency => 'Diberi tahu dan dapat melihat lokasi saat Anda menekan SOS.',
        };
    }

    /** Tipe resource pada kebijakan berbagi (Access) dan konteks otorisasi. */
    public function resourceType(): string
    {
        return 'location.'.$this->value;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
