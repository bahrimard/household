<?php

declare(strict_types=1);

namespace App\Modules\Family\Events;

final readonly class MemberJoined
{
    public function __construct(
        public string $householdId,
        public string $personId,
        public string $roleKey,
    ) {}
}
