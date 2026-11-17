<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Income = 'income';
    case Expense = 'expense';

    public function label(): string
    {
        return match ($this) {
            self::Asset => 'Aset',
            self::Liability => 'Kewajiban',
            self::Equity => 'Ekuitas',
            self::Income => 'Pendapatan',
            self::Expense => 'Beban',
        };
    }

    /** Aset dan beban bersaldo normal debit; sisanya kredit (akun kontra berlawanan, ditangani lewat tanda). */
    public function isDebitNormal(): bool
    {
        return $this === self::Asset || $this === self::Expense;
    }

    public function isBalanceSheet(): bool
    {
        return in_array($this, [self::Asset, self::Liability, self::Equity], true);
    }

    /** Saldo dalam "tanda kelompok": aset/beban = debit − kredit; kewajiban/ekuitas/pendapatan = kredit − debit. */
    public function signedBalance(string $debit, string $credit): string
    {
        return $this->isDebitNormal() ? bcsub($debit, $credit, 4) : bcsub($credit, $debit, 4);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }
}
