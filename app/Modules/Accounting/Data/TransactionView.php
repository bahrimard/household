<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Data;

final readonly class TransactionView
{
    public function __construct(
        public string $id,
        public string $householdId,
        public string $type,
        public string $status,      // draft | pending | posted | voided
        public string $date,        // Y-m-d
        public string $description,
        public string $amount,
        public string $currency,
        public ?string $fromAccountId,
        public ?string $toAccountId,
        public ?string $categoryAccountId,
        public ?string $journalEntryId,
        public ?string $assetId,
    ) {}
}
