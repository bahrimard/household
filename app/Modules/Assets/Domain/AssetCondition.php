<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

/** Kondisi fisik aset; faktor dipakai hanya pada estimasi nilai pasar dari biaya perolehan (bukan dari valuasi yang sudah ada). */
enum AssetCondition: string
{
    case New = 'new';
    case Excellent = 'excellent';
    case Good = 'good';
    case Fair = 'fair';
    case Poor = 'poor';

    public function label(): string
    {
        return match ($this) {
            self::New => 'Baru',
            self::Excellent => 'Sangat baik',
            self::Good => 'Baik',
            self::Fair => 'Cukup',
            self::Poor => 'Buruk',
        };
    }

    public function factor(): string
    {
        return match ($this) {
            self::New => '1.0000',
            self::Excellent => '0.9500',
            self::Good => '0.8500',
            self::Fair => '0.7000',
            self::Poor => '0.5000',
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
