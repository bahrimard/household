<?php

declare(strict_types=1);

namespace App\Modules\Planning\Domain;

use Carbon\CarbonImmutable;

/** Satu kemunculan acara berulang. Waktu dalam UTC; `originalDate` = tanggal lokal awal kemunculan (kunci pengecualian). */
final readonly class Occurrence
{
    public function __construct(
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public string $originalDate,
    ) {}
}
