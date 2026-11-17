<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

/** Satu baris jadwal penyusutan (bulanan). Semua uang berupa string desimal. */
final readonly class DepreciationPeriod
{
    public function __construct(
        public int $number,
        public string $periodStart,       // Y-m-d
        public string $periodEnd,         // Y-m-d (akhir bulan)
        public string $amount,
        public string $accumulated,
        public string $bookValueAfter,
    ) {}
}
