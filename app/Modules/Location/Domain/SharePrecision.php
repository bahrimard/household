<?php

declare(strict_types=1);

namespace App\Modules\Location\Domain;

use App\Shared\Domain\DomainRuleViolation;

enum SharePrecision: string
{
    case Exact = 'exact';
    case Approx = 'approx';

    public static function parse(mixed $input): self
    {
        return self::tryFrom((string) $input) ?? throw new DomainRuleViolation('Presisi lokasi harus "exact" atau "approx".', 'precision');
    }

    public function label(): string
    {
        return $this === self::Exact ? 'Tepat' : 'Perkiraan (±1 km)';
    }

    public function apply(Coordinates $coordinates): Coordinates
    {
        return $this === self::Approx ? $coordinates->approximate() : $coordinates;
    }
}
