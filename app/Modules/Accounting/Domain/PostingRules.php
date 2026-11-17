<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

use App\Modules\Accounting\Data\JournalLineData;
use App\Shared\Domain\DomainRuleViolation;

/**
 * Aturan posting per tipe transaksi (ADR-0003 poin 5, PRD §6.3).
 *
 *   income        Dr to(aset)            / Cr category(pendapatan)
 *   expense       Dr category(beban)     / Cr from(aset|kewajiban)
 *   transfer      Dr to(neraca)          / Cr from(neraca)     — tidak pernah menjadi pendapatan/beban
 *   purchase      Dr to(aset non-kas)    / Cr from(aset|kewajiban) — pembelian aset BUKAN beban
 *   sale          Dr to(aset)            / Cr category(pendapatan)
 *   loan          Dr to(aset)            / Cr from(kewajiban)
 *   debt_repayment Dr to(kewajiban)      / Cr from(aset)
 *   receivable    Dr to(aset non-kas)    / Cr category(pendapatan)
 *   payable       Dr category(beban)     / Cr to(kewajiban)
 * adjustment, asset_acquisition, asset_disposal dan formulir lanjutan memakai baris jurnal eksplisit.
 */
final class PostingRules
{
    private const ASSET = [AccountType::Asset];

    private const BALANCE_SHEET_PAIR = [AccountType::Asset, AccountType::Liability];

    /**
     * @return list<JournalLineData>
     *
     * @throws DomainRuleViolation
     */
    public static function lines(
        TransactionType $type,
        string $amount,
        ?AccountRef $from,
        ?AccountRef $to,
        ?AccountRef $category,
        ?string $personId = null,
    ): array {
        $amount = Amount::parsePositive($amount);

        [$debit, $credit] = match ($type) {
            TransactionType::Income => [
                self::expect($to, self::ASSET, 'tujuan (to)', 'to_account_id'),
                self::expect($category, [AccountType::Income], 'kategori', 'category_account_id'),
            ],
            TransactionType::Expense => [
                self::expect($category, [AccountType::Expense], 'kategori', 'category_account_id'),
                self::expect($from, self::BALANCE_SHEET_PAIR, 'sumber (from)', 'from_account_id'),
            ],
            TransactionType::Transfer => self::transfer($from, $to),
            TransactionType::Purchase => self::purchase($from, $to),
            TransactionType::Sale => [
                self::expect($to, self::ASSET, 'tujuan (to)', 'to_account_id'),
                self::expect($category, [AccountType::Income], 'kategori', 'category_account_id'),
            ],
            TransactionType::Loan => [
                self::expect($to, self::ASSET, 'tujuan (to)', 'to_account_id'),
                self::expect($from, [AccountType::Liability], 'sumber (from)', 'from_account_id'),
            ],
            TransactionType::DebtRepayment => [
                self::expect($to, [AccountType::Liability], 'tujuan (to)', 'to_account_id'),
                self::expect($from, self::ASSET, 'sumber (from)', 'from_account_id'),
            ],
            TransactionType::Receivable => [
                self::nonCash(self::expect($to, self::ASSET, 'piutang (to)', 'to_account_id'), 'to_account_id'),
                self::expect($category, [AccountType::Income], 'kategori', 'category_account_id'),
            ],
            TransactionType::Payable => [
                self::expect($category, [AccountType::Expense], 'kategori', 'category_account_id'),
                self::expect($to, [AccountType::Liability], 'utang (to)', 'to_account_id'),
            ],
            default => throw new DomainRuleViolation('Tipe '.$type->label().' wajib memakai baris jurnal eksplisit (formulir lanjutan).', 'type'),
        };

        return [
            new JournalLineData($debit->id, debit: $amount, credit: '0', personId: $personId),
            new JournalLineData($credit->id, debit: '0', credit: $amount, personId: $personId),
        ];
    }

    /**
     * Pemeriksaan tambahan untuk baris jurnal eksplisit agar aturan tipe tidak dilanggar lewat formulir lanjutan.
     *
     * @param  list<JournalLineData>  $lines
     * @param  array<string, AccountRef>  $accounts
     */
    public static function assertExplicitLines(TransactionType $type, array $lines, array $accounts): void
    {
        foreach ($lines as $line) {
            $account = $accounts[$line->accountId] ?? null;
            if ($account === null) {
                continue;
            }
            $isDebit = bccomp($line->debit, '0', 4) > 0;

            if ($type === TransactionType::Transfer && ! $account->type->isBalanceSheet()) {
                throw new DomainRuleViolation('Transfer tidak boleh menyentuh akun pendapatan/beban ('.$account->label().').', 'lines');
            }
            if (in_array($type, [TransactionType::Purchase, TransactionType::AssetAcquisition], true)
                && $isDebit && $account->type === AccountType::Expense) {
                throw new DomainRuleViolation('Pembelian/perolehan aset tidak boleh dicatat sebagai beban ('.$account->label().').', 'lines');
            }
        }
    }

    /** @return array{0: AccountRef, 1: AccountRef} */
    private static function transfer(?AccountRef $from, ?AccountRef $to): array
    {
        $to = self::expect($to, self::BALANCE_SHEET_PAIR, 'tujuan (to)', 'to_account_id');
        $from = self::expect($from, self::BALANCE_SHEET_PAIR, 'sumber (from)', 'from_account_id');
        if ($from->id === $to->id) {
            throw new DomainRuleViolation('Akun sumber dan tujuan transfer harus berbeda.', 'to_account_id');
        }

        return [$to, $from];
    }

    /** @return array{0: AccountRef, 1: AccountRef} */
    private static function purchase(?AccountRef $from, ?AccountRef $to): array
    {
        $to = self::nonCash(self::expect($to, self::ASSET, 'aset yang dibeli (to)', 'to_account_id'), 'to_account_id');
        $from = self::expect($from, self::BALANCE_SHEET_PAIR, 'sumber pembayaran (from)', 'from_account_id');
        if ($from->id === $to->id) {
            throw new DomainRuleViolation('Akun sumber dan tujuan harus berbeda.', 'to_account_id');
        }

        return [$to, $from];
    }

    private static function nonCash(AccountRef $account, string $field): AccountRef
    {
        if ($account->isCash) {
            throw new DomainRuleViolation('Akun '.$account->label().' adalah akun kas/bank; gunakan tipe transfer atau pemasukan.', $field);
        }

        return $account;
    }

    /**
     * @param  list<AccountType>  $allowed
     */
    private static function expect(?AccountRef $account, array $allowed, string $label, string $field): AccountRef
    {
        if ($account === null) {
            throw new DomainRuleViolation("Akun {$label} wajib diisi.", $field);
        }
        if (! in_array($account->type, $allowed, true)) {
            $names = implode(' / ', array_map(fn (AccountType $t) => mb_strtolower($t->label()), $allowed));
            throw new DomainRuleViolation("Akun {$label} harus bertipe {$names}, bukan ".mb_strtolower($account->type->label()).' ('.$account->label().').', $field);
        }

        return $account;
    }
}
