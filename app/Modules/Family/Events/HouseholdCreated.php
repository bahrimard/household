<?php

declare(strict_types=1);

namespace App\Modules\Family\Events;

final readonly class HouseholdCreated
{
    public function __construct(
        public string $householdId,
        public string $baseCurrency,
        public string $ownerPersonId,
        public ?string $creatorUserId,
    ) {}
}
