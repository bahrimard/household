<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

enum TransactionType: string
{
    case Income = 'income';
    case Expense = 'expense';
    case Transfer = 'transfer';
    case Purchase = 'purchase';
    case Sale = 'sale';
    case Loan = 'loan';
    case DebtRepayment = 'debt_repayment';
    case Receivable = 'receivable';
    case Payable = 'payable';
    case AssetAcquisition = 'asset_acquisition';
    case AssetDisposal = 'asset_disposal';
    case Adjustment = 'adjustment';

    public function label(): string
    {
        return match ($this) {
            self::Income => 'Pemasukan',
            self::Expense => 'Pengeluaran',
            self::Transfer => 'Transfer',
            self::Purchase => 'Pembelian',
            self::Sale => 'Penjualan',
            self::Loan => 'Pinjaman',
            self::DebtRepayment => 'Pelunasan utang',
            self::Receivable => 'Piutang',
            self::Payable => 'Utang usaha',
            self::AssetAcquisition => 'Perolehan aset',
            self::AssetDisposal => 'Pelepasan aset',
            self::Adjustment => 'Penyesuaian',
        };
    }

    /** Tipe yang diterjemahkan otomatis oleh aturan posting (form sederhana); sisanya wajib baris jurnal eksplisit. */
    public function hasSimpleRule(): bool
    {
        return ! in_array($this, [self::AssetAcquisition, self::AssetDisposal, self::Adjustment], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }
}
