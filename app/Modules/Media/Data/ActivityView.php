<?php

declare(strict_types=1);

namespace App\Modules\Media\Data;

final readonly class ActivityView
{
    public function __construct(
        public string $id,
        public string $householdId,
        public string $title,
        public string $kind,
        public string $startsOn,
        public ?string $endsOn,
        public string $status,
    ) {}
}
