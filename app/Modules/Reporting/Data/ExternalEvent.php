<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Data;

use Carbon\CarbonImmutable;

final readonly class ExternalEvent
{
    public function __construct(
        public ?string $externalId,
        public string $title,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public bool $allDay = false,
        public ?string $description = null,
        public ?string $location = null,
    ) {}
}
