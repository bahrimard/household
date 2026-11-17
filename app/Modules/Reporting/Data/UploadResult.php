<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Data;

final readonly class UploadResult
{
    public function __construct(
        public string $externalId,
        public string $url,
        public string $status,   // processing | ready | failed
    ) {}
}
