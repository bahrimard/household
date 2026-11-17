<?php

declare(strict_types=1);

namespace Tests\Unit\Accounting;

use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Domain\AccountRef;
use App\Modules\Accounting\Domain\AccountType;
use App\Modules\Accounting\Domain\JournalValidator;
use App\Modules\Accounting\Domain\PostingRules;
use App\Modules\Accounting\Domain\TransactionType;
use App\Shared\Domain\DomainRuleViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PostingRulesTest extends TestCase
{
    private const H = 'h-1';

    private function acct(string $id, AccountType $type, bool $cash = false, bool $contra = false, bool $postable = true, bool $active = true, string $currency = 'IDR'): AccountRef
    {
        return new AccountRef($id, self::H, $id, 'Akun '.$id, $type, $contra, $cash, $postable, $active, $currency);
    }

    /** @param  list<JournalLineData>  $lines */
    private function summary(array $lines): array
    {
        return array_map(fn (JournalLineData $l) => [$l->accountId, $l->debit, $l->credit], $lines);
    }

    public function test_income_debit_kas_kredit_pendapatan(): void
    {
        $lines = PostingRules::lines(TransactionType::Income, '5000000', null, $this->acct('bank', AccountType::Asset, true), $this->acct('gaji', AccountType::Income));

        $this->assertSame([['bank', '5000000.0000', '0'], ['gaji', '0', '5000000.0000']], $this->summary($lines));
    }

    public function test_expense_debit_beban_kredit_sumber(): void
    {
        $lines = PostingRules::lines(TransactionType::Expense, '250000.50', $this->acct('bank', AccountType::Asset, true), null, $this->acct('makan', AccountType::Expense));

        $this->assertSame([['makan', '250000.5000', '0'], ['bank', '0', '250000.5000']], $this->summary($lines));
    }

    public function test_expense_dari_kartu_kredit_kewajiban_diizinkan(): void
    {
        $lines = PostingRules::lines(TransactionType::Expense, '100', $this->acct('cc', AccountType::Liability), null, $this->acct('makan', AccountType::Expense));

        $this->assertSame('cc', $lines[1]->accountId);
    }

    public function test_transfer_hanya_menyentuh_akun_neraca_dan_tidak_pernah_pendapatan_atau_beban(): void
    {
        $lines = PostingRules::lines(TransactionType::Transfer, '100', $this->acct('kas', AccountType::Asset, true), $this->acct('bank', AccountType::Asset, true), null);
        $this->assertSame([['bank', '100.0000', '0'], ['kas', '0', '100.0000']], $this->summary($lines));

        $this->expectException(DomainRuleViolation::class);
        PostingRules::lines(TransactionType::Transfer, '100', $this->acct('kas', AccountType::Asset, true), $this->acct('makan', AccountType::Expense), null);
    }

    public function test_transfer_ke_akun_yang_sama_ditolak(): void
    {
        $this->expectException(DomainRuleViolation::class);
        PostingRules::lines(TransactionType::Transfer, '100', $this->acct('kas', AccountType::Asset, true), $this->acct('kas', AccountType::Asset, true), null);
    }

    public function test_pembelian_aset_debit_aset_bukan_beban(): void
    {
        $lines = PostingRules::lines(TransactionType::Purchase, '8000000', $this->acct('bank', AccountType::Asset, true), $this->acct('elektronik', AccountType::Asset), null);
        $this->assertSame([['elektronik', '8000000.0000', '0'], ['bank', '0', '8000000.0000']], $this->summary($lines));

        $this->expectException(DomainRuleViolation::class);
        PostingRules::lines(TransactionType::Purchase, '8000000', $this->acct('bank', AccountType::Asset, true), $this->acct('beban', AccountType::Expense), null);
    }

    public function test_pembelian_ke_akun_kas_ditolak(): void
    {
        $this->expectException(DomainRuleViolation::class);
        PostingRules::lines(TransactionType::Purchase, '1', $this->acct('bank', AccountType::Asset, true), $this->acct('kas', AccountType::Asset, true), null);
    }

    public function test_sale_loan_debt_repayment_receivable_payable(): void
    {
        $sale = PostingRules::lines(TransactionType::Sale, '10', null, $this->acct('kas', AccountType::Asset, true), $this->acct('usaha', AccountType::Income));
        $this->assertSame([['kas', '10.0000', '0'], ['usaha', '0', '10.0000']], $this->summary($sale));

        $loan = PostingRules::lines(TransactionType::Loan, '10', $this->acct('pinjam', AccountType::Liability), $this->acct('bank', AccountType::Asset, true), null);
        $this->assertSame([['bank', '10.0000', '0'], ['pinjam', '0', '10.0000']], $this->summary($loan));

        $repay = PostingRules::lines(TransactionType::DebtRepayment, '10', $this->acct('bank', AccountType::Asset, true), $this->acct('pinjam', AccountType::Liability), null);
        $this->assertSame([['pinjam', '10.0000', '0'], ['bank', '0', '10.0000']], $this->summary($repay));

        $recv = PostingRules::lines(TransactionType::Receivable, '10', null, $this->acct('piutang', AccountType::Asset), $this->acct('sewa', AccountType::Income));
        $this->assertSame([['piutang', '10.0000', '0'], ['sewa', '0', '10.0000']], $this->summary($recv));

        $pay = PostingRules::lines(TransactionType::Payable, '10', null, $this->acct('utang', AccountType::Liability), $this->acct('listrik', AccountType::Expense));
        $this->assertSame([['listrik', '10.0000', '0'], ['utang', '0', '10.0000']], $this->summary($pay));
    }

    /** @return array<string, array{TransactionType, ?AccountType, ?AccountType, ?AccountType}> */
    public static function invalidSides(): array
    {
        return [
            'income ke akun beban' => [TransactionType::Income, null, AccountType::Expense, AccountType::Income],
            'income kategori beban' => [TransactionType::Income, null, AccountType::Asset, AccountType::Expense],
            'expense kategori pendapatan' => [TransactionType::Expense, AccountType::Asset, null, AccountType::Income],
            'expense dari ekuitas' => [TransactionType::Expense, AccountType::Equity, null, AccountType::Expense],
            'loan dari aset' => [TransactionType::Loan, AccountType::Asset, AccountType::Asset, null],
            'debt repayment ke aset' => [TransactionType::DebtRepayment, AccountType::Asset, AccountType::Asset, null],
            'payable ke aset' => [TransactionType::Payable, null, AccountType::Asset, AccountType::Expense],
        ];
    }

    #[DataProvider('invalidSides')]
    public function test_tipe_akun_per_sisi_divalidasi(TransactionType $type, ?AccountType $from, ?AccountType $to, ?AccountType $category): void
    {
        $this->expectException(DomainRuleViolation::class);
        PostingRules::lines(
            $type, '10',
            $from !== null ? $this->acct('from', $from) : null,
            $to !== null ? $this->acct('to', $to) : null,
            $category !== null ? $this->acct('cat', $category) : null,
        );
    }

    public function test_akun_wajib_ada_dan_jumlah_harus_positif(): void
    {
        try {
            PostingRules::lines(TransactionType::Income, '10', null, null, $this->acct('gaji', AccountType::Income));
            $this->fail('seharusnya gagal');
        } catch (DomainRuleViolation $e) {
            $this->assertSame('to_account_id', $e->field);
        }

        $this->expectException(DomainRuleViolation::class);
        PostingRules::lines(TransactionType::Income, '0', null, $this->acct('bank', AccountType::Asset, true), $this->acct('gaji', AccountType::Income));
    }

    public function test_tipe_penyesuaian_dan_aset_wajib_baris_eksplisit(): void
    {
        $this->expectException(DomainRuleViolation::class);
        PostingRules::lines(TransactionType::Adjustment, '10', null, null, null);
    }

    public function test_baris_eksplisit_transfer_tidak_boleh_menyentuh_pendapatan_beban_dan_pembelian_tidak_boleh_mendebit_beban(): void
    {
        $accounts = ['kas' => $this->acct('kas', AccountType::Asset, true), 'beban' => $this->acct('beban', AccountType::Expense)];
        $lines = [new JournalLineData('beban', '10'), new JournalLineData('kas', '0', '10')];

        foreach ([TransactionType::Transfer, TransactionType::Purchase, TransactionType::AssetAcquisition] as $type) {
            try {
                PostingRules::assertExplicitLines($type, JournalValidator::normalize($lines), $accounts);
                $this->fail("{$type->value} seharusnya ditolak");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }

        PostingRules::assertExplicitLines(TransactionType::Adjustment, JournalValidator::normalize($lines), $accounts);
        $this->addToAssertionCount(1);
    }
}
