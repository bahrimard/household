<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Data\AccountView;

/**
 * Memastikan akun-akun yang dibutuhkan modul Aset ada di bagan akun rumah tangga (idempoten, lewat kontrak Accounting):
 * 1590 Akumulasi Penyusutan (aset, kontra), 5830 Beban Penyusutan, 4910 Laba Penjualan Aset, 5840 Rugi Penjualan Aset,
 * serta akun aset per kategori (1500/1510/1520/1530/1900).
 */
final class AssetAccounts
{
    public const ACCUMULATED = '1590';

    public const EXPENSE = '5830';

    public const GAIN = '4910';

    public const LOSS = '5840';

    /** @var array<int|string, string> kode akun aset bawaan → nama */
    public const ASSET_ACCOUNTS = [
        '1500' => 'Kendaraan',
        '1510' => 'Elektronik',
        '1520' => 'Furnitur',
        '1530' => 'Properti',
        '1900' => 'Aset Lain',
    ];

    public function __construct(private readonly AccountDirectory $accounts) {}

    /** @return array{accumulated: AccountView, expense: AccountView, gain: AccountView, loss: AccountView} */
    public function ensure(string $householdId): array
    {
        return [
            'accumulated' => $this->accounts->ensureAccount($householdId, self::ACCUMULATED, 'Akumulasi Penyusutan', 'asset', '1000', isContra: true),
            'expense' => $this->accounts->ensureAccount($householdId, self::EXPENSE, 'Beban Penyusutan', 'expense', '5000'),
            'gain' => $this->accounts->ensureAccount($householdId, self::GAIN, 'Laba Penjualan Aset', 'income', '4000'),
            'loss' => $this->accounts->ensureAccount($householdId, self::LOSS, 'Rugi Penjualan Aset', 'expense', '5000'),
        ];
    }

    /** Akun aset bawaan sebuah kategori (dibuat bila rumah tangga belum memilikinya). */
    public function assetAccountFor(string $householdId, string $code): AccountView
    {
        $name = self::ASSET_ACCOUNTS[$code] ?? 'Aset Lain';
        $code = isset(self::ASSET_ACCOUNTS[$code]) ? $code : '1900';

        return $this->accounts->ensureAccount($householdId, $code, $name, 'asset', '1000');
    }
}
