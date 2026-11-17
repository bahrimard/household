<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Data;

final readonly class PostedJournal
{
    public function __construct(
        public string $transactionId,
        public string $journalEntryId,
    ) {}
}
