<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

use App\Modules\Accounting\Data\JournalLineData;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;

/** Validasi jurnal berimbang dan aturan akun (dipakai PostingService sebelum menulis ke buku besar). */
final class JournalValidator
{
    /**
     * Menormalkan jumlah baris dan memastikan setiap baris tepat satu sisi positif.
     *
     * @param  list<JournalLineData>  $lines
     * @return list<JournalLineData>
     *
     * @throws DomainRuleViolation
     */
    public static function normalize(array $lines): array
    {
        if (count($lines) < 2) {
            throw new DomainRuleViolation('Jurnal minimal memiliki dua baris.', 'lines');
        }

        $result = [];
        foreach ($lines as $i => $line) {
            $debit = Amount::parse($line->debit, "lines.{$i}.debit");
            $credit = Amount::parse($line->credit, "lines.{$i}.credit");
            $debitPositive = Decimal::cmp($debit, '0') > 0;
            $creditPositive = Decimal::cmp($credit, '0') > 0;
            if ($debitPositive === $creditPositive) {
                throw new DomainRuleViolation('Setiap baris jurnal harus memiliki tepat satu nilai debit atau kredit lebih dari nol (baris '.($i + 1).').', "lines.{$i}");
            }
            $result[] = new JournalLineData($line->accountId, $debit, $credit, $line->memo, $line->personId);
        }

        return $result;
    }

    /**
     * @param  list<JournalLineData>  $lines
     *
     * @throws DomainRuleViolation
     */
    public static function assertBalanced(array $lines): void
    {
        [$debit, $credit] = self::totals($lines);
        if (Decimal::cmp($debit, $credit) !== 0) {
            throw new DomainRuleViolation("Jurnal tidak seimbang: total debit {$debit} ≠ total kredit {$credit}.", 'lines');
        }
        if (Decimal::cmp($debit, '0') <= 0) {
            throw new DomainRuleViolation('Total jurnal harus lebih besar dari nol.', 'lines');
        }
    }

    /**
     * @param  list<JournalLineData>  $lines
     * @return array{0: string, 1: string} [total debit, total kredit]
     */
    public static function totals(array $lines): array
    {
        $debit = '0';
        $credit = '0';
        foreach ($lines as $line) {
            $debit = Decimal::add($debit, $line->debit);
            $credit = Decimal::add($credit, $line->credit);
        }

        return [$debit, $credit];
    }

    /**
     * Setiap akun harus ada, milik rumah tangga, dapat diposting, aktif, dan bermata uang sama.
     *
     * @param  list<JournalLineData>  $lines
     * @param  array<string, AccountRef>  $accounts  id → akun (sudah dimuat dengan filter rumah tangga)
     *
     * @throws DomainRuleViolation
     */
    public static function assertAccounts(string $householdId, string $currency, array $lines, array $accounts): void
    {
        foreach ($lines as $i => $line) {
            $account = $accounts[$line->accountId] ?? null;
            if ($account === null || $account->householdId !== $householdId) {
                throw new DomainRuleViolation('Akun tidak ditemukan pada rumah tangga ini.', "lines.{$i}.account_id");
            }
            if (! $account->isPostable) {
                throw new DomainRuleViolation('Akun '.$account->label().' adalah akun grup dan tidak dapat diposting.', "lines.{$i}.account_id");
            }
            if (! $account->isActive) {
                throw new DomainRuleViolation('Akun '.$account->label().' tidak aktif.', "lines.{$i}.account_id");
            }
            if ($account->currency !== $currency) {
                throw new DomainRuleViolation('Mata uang akun '.$account->label()." ({$account->currency}) berbeda dengan mata uang transaksi ({$currency}).", "lines.{$i}.account_id");
            }
        }
    }
}
