<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

/** Definisi "tidak rugi" yang dipilih pengguna (PRD §7.3 daftar kebijakan harga). */
enum PricingPolicy: string
{
    case BookValue = 'book_value';
    case AcquisitionCost = 'acquisition_cost';
    case OwnershipCost = 'ownership_cost';
    case MarketValue = 'market_value';
    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::BookValue => 'Pulihkan nilai buku',
            self::AcquisitionCost => 'Pulihkan biaya perolehan',
            self::OwnershipCost => 'Pulihkan biaya perolehan + biaya pemeliharaan',
            self::MarketValue => 'Ikuti estimasi nilai pasar',
            self::Custom => 'Target kustom',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $c) {
            $options[$c->value] = $c->label();
        }

        return $options;
    }
}
