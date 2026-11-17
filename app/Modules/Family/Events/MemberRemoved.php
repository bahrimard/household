<?php

declare(strict_types=1);

namespace App\Modules\Family\Events;

/** Keanggotaan dicabut. Identitas person & relasi tetap ada; akses ke data rumah tangga berhenti. */
final readonly class MemberRemoved
{
    public function __construct(
        public string $householdId,
        public string $personId,
        public ?string $userId,
    ) {}
}
