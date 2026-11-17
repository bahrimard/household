<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Contracts;

use App\Modules\Accounting\Data\TransactionView;

interface TransactionReader
{
    public function find(string $householdId, string $transactionId): ?TransactionView;

    /** Tautkan transaksi pembelian yang sudah diposting dengan aset (alur Purchase-to-Asset, PRD §14.1). */
    public function linkAsset(string $householdId, string $transactionId, string $assetId): void;
}
