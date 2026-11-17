<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Data;

final readonly class LiveBroadcast
{
    public function __construct(
        public string $externalId,
        public string $watchUrl,
        public string $ingestUrl,
        public string $streamKey,
    ) {}
}
