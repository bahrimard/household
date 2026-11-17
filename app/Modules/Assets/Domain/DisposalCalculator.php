<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;

/**
 * Perhitungan laba/rugi pelepasan dan rencana jurnalnya (PRD §7.4).
 *
 *   nilai_buku   = biaya - akumulasi (akumulasi dari penyusutan yang SUDAH diposting)
 *   hasil_bersih = harga_jual - biaya_jual
 *   laba/rugi    = hasil_bersih - nilai_buku           (+ laba, - rugi, 0 impas)
 *
 * Jurnal (selalu seimbang, baris bernilai nol tidak dibuat):
 *   Dr  akun penerimaan (kas/bank)      hasil_bersih
 *   Dr  akumulasi penyusutan (1590)     akumulasi
 *   Dr  rugi penjualan aset (5840)      -laba/rugi   bila rugi
 *   Cr  laba penjualan aset (4910)      laba/rugi    bila laba
 *   Cr  akun aset                       biaya
 */
final class DisposalCalculator
{
    public const ROLE_PROCEEDS = 'proceeds';

    public const ROLE_ACCUMULATED = 'accumulated';

    public const ROLE_LOSS = 'loss';

    public const ROLE_GAIN = 'gain';

    public const ROLE_ASSET = 'asset';

    /**
     * @return array{book_value: string, net_proceeds: string, gain_loss: string, lines: list<array{role: string, debit: string, credit: string}>}
     *
     * @throws DomainRuleViolation
     */
    public static function compute(string $cost, string $accumulated, string $proceeds, string $sellingCosts = '0'): array
    {
        $cost = Decimal::normalize($cost);
        $accumulated = Decimal::normalize($accumulated);
        $proceeds = Decimal::normalize($proceeds);
        $sellingCosts = Decimal::normalize($sellingCosts);

        if (Decimal::cmp($accumulated, $cost) > 0) {
            throw new DomainRuleViolation('Akumulasi penyusutan melebihi biaya perolehan; data aset tidak konsisten.');
        }
        if (Decimal::cmp($sellingCosts, $proceeds) > 0) {
            throw new DomainRuleViolation('Biaya penjualan tidak boleh melebihi harga jual.', 'selling_costs');
        }

        $book = Decimal::sub($cost, $accumulated);
        $net = Decimal::sub($proceeds, $sellingCosts);
        $gainLoss = Decimal::sub($net, $book);

        $lines = [];
        $add = function (string $role, string $debit, string $credit) use (&$lines): void {
            if (Decimal::cmp($debit, '0') > 0 || Decimal::cmp($credit, '0') > 0) {
                $lines[] = ['role' => $role, 'debit' => $debit, 'credit' => $credit];
            }
        };
        $add(self::ROLE_PROCEEDS, $net, '0.0000');
        $add(self::ROLE_ACCUMULATED, $accumulated, '0.0000');
        if (Decimal::cmp($gainLoss, '0') < 0) {
            $add(self::ROLE_LOSS, Decimal::neg($gainLoss), '0.0000');
        }
        $add(self::ROLE_ASSET, '0.0000', $cost);
        if (Decimal::cmp($gainLoss, '0') > 0) {
            $add(self::ROLE_GAIN, '0.0000', $gainLoss);
        }

        return ['book_value' => $book, 'net_proceeds' => $net, 'gain_loss' => $gainLoss, 'lines' => $lines];
    }
}
