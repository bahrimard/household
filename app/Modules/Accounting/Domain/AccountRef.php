<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

/** Ringkasan akun yang dibutuhkan aturan domain (tanpa Eloquent). */
final readonly class AccountRef
{
    public function __construct(
        public string $id,
        public string $householdId,
        public string $code,
        public string $name,
        public AccountType $type,
        public bool $isContra = false,
        public bool $isCash = false,
        public bool $isPostable = true,
        public bool $isActive = true,
        public string $currency = 'IDR',
    ) {}

    public function label(): string
    {
        return $this->code.' '.$this->name;
    }
}
