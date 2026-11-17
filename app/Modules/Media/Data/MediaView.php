<?php

declare(strict_types=1);

namespace App\Modules\Media\Data;

final readonly class MediaView
{
    public function __construct(
        public string $id,
        public string $householdId,
        public string $ownerPersonId,
        public string $type,            // photo | video | audio | document | other
        public string $originalName,
        public string $mime,
        public int $size,
        public string $status,          // ready | quarantined | failed
        public string $classification,  // nilai DataClassification
    ) {}
}
