<?php

declare(strict_types=1);

namespace App\Modules\Planning\Data;

use Carbon\CarbonImmutable;

final readonly class EventSummary
{
    public function __construct(
        public string $id,
        public string $title,
        public string $kind,
        public CarbonImmutable $startsAt,
        public ?CarbonImmutable $endsAt,
        public bool $allDay,
        public ?string $location,
    ) {}
}
