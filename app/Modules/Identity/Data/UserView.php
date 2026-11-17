<?php

declare(strict_types=1);

namespace App\Modules\Identity\Data;

final readonly class UserView
{
    public function __construct(
        public string $id,
        public string $name,
        public string $email,
        public string $locale,
        public string $timezone,
        public string $status,
    ) {}

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
