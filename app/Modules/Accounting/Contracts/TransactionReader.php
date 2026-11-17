<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Contracts;

use App\Modules\Accounting\Data\TransactionView;

interface TransactionReader
{
    public function find(string $householdId, string $transactionId): ?TransactionView;

    /**
     * Transaksi pembelian yang sudah diposting dan belum ditautkan ke aset (terbaru dulu), untuk pemilih "daftarkan sebagai aset".
     *
     * @return list<TransactionView>
     */
    public function unlinkedAssetPurchases(string $householdId, int $limit = 50): array;

    /** Tautkan transaksi pembelian yang sudah diposting dengan aset (alur Purchase-to-Asset, PRD §14.1). */
    public function linkAsset(string $householdId, string $transactionId, string $assetId): void;
}
