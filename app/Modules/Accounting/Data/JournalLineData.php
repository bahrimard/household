<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Data;

/** Satu baris jurnal. Tepat satu dari $debit/$credit bernilai > 0; keduanya string desimal. */
final readonly class JournalLineData
{
    public function __construct(
        public string $accountId,
        public string $debit = '0',
        public string $credit = '0',
        public ?string $memo = null,
        public ?string $personId = null,
    ) {}
}
