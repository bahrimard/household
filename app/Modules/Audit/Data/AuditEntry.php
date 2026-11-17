<?php

declare(strict_types=1);

namespace App\Modules\Audit\Data;

final readonly class AuditEntry
{
    public function __construct(
        public string $action,
        public ?string $userId,
        public string $at,
    ) {}
}
