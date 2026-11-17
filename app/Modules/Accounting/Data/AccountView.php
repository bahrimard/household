<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Data;

final readonly class AccountView
{
    public function __construct(
        public string $id,
        public string $householdId,
        public string $code,
        public string $name,
        public string $type,        // asset | liability | equity | income | expense
        public bool $isContra,
        public bool $isCash,        // kas/bank/e-wallet (dipakai laporan arus kas)
        public ?string $parentId,
        public bool $isPostable,
    ) {}
}
