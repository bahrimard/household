<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Data;

final readonly class ActivityExpense
{
    public function __construct(
        public string $transactionId,
        public string $date,
        public string $description,
        public string $amount,
        public string $currency,
        public ?string $accountName,
    ) {}
}
