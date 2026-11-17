<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

enum DepreciationMethod: string
{
    case StraightLine = 'straight_line';
    case DecliningBalance = 'declining_balance';
    case DoubleDeclining = 'double_declining';

    public function label(): string
    {
        return match ($this) {
            self::StraightLine => 'Garis lurus',
            self::DecliningBalance => 'Saldo menurun',
            self::DoubleDeclining => 'Saldo menurun ganda',
        };
    }

    /** Faktor pengali tarif garis lurus untuk metode saldo menurun (null = garis lurus). */
    public function defaultFactor(): ?string
    {
        return match ($this) {
            self::StraightLine => null,
            self::DecliningBalance => '1.5',
            self::DoubleDeclining => '2',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $m) => $m->value, self::cases());
    }
}
