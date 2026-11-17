<?php

declare(strict_types=1);

namespace App\Modules\Family\Data;

final readonly class PersonView
{
    public function __construct(
        public string $id,
        public string $fullName,
        public ?string $userId,
        public ?string $birthDate,
        public bool $isDeceased,
    ) {}
}
