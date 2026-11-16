<?php

declare(strict_types=1);

namespace App\Modules\Family\Data;

final readonly class HouseholdView
{
    public function __construct(
        public string $id,
        public string $name,
        public string $baseCurrency,
        public string $timezone,
        public string $status,
    ) {}
}
