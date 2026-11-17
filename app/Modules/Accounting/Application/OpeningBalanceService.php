<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Data\PostedJournal;
use App\Modules\Accounting\Data\PostJournal;
use App\Modules\Accounting\Domain\AccountType;
use App\Modules\Accounting\Domain\Amount;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/** Saldo awal: aset didebit, kewajiban dikredit, selisih bersih ke akun ekuitas 3100 (Saldo Awal). */
final class OpeningBalanceService
{
    public function __construct(
        private readonly AccountRefs $accounts,
        private readonly AccountService $accountService,
        private readonly PostingService $posting,
    ) {}

    /**
     * @param  array<string, string>  $balances  id akun (aset/kewajiban) → saldo awal (≥ 0)
     */
    public function record(string $householdId, string $userId, string $date, array $balances, ?string $idempotencyKey = null): PostedJournal
    {
        $balances = array_filter(array_map(fn ($v) => Amount::parse($v === '' ? '0' : $v, 'balances'), $balances), fn ($v) => Decimal::cmp($v, '0') > 0);
        if ($balances === []) {
            throw new DomainRuleViolation('Isi minimal satu saldo awal yang lebih besar dari nol.', 'balances');
        }
        $refs = $this->accounts->load($householdId, array_keys($balances));

        return DB::transaction(function () use ($householdId, $userId, $date, $balances, $refs, $idempotencyKey) {
            $equity = $this->accountService->ensure($householdId, '3100', 'Saldo Awal', 'equity', '3000', false, false);
            $lines = [];
            $net = '0';
            foreach ($balances as $accountId => $amount) {
                $ref = $refs[$accountId] ?? throw new DomainRuleViolation('Akun tidak ditemukan pada rumah tangga ini.', 'balances');
                if ($ref->isContra || ! in_array($ref->type, [AccountType::Asset, AccountType::Liability], true)) {
                    throw new DomainRuleViolation('Saldo awal hanya untuk akun aset atau kewajiban non-kontra ('.$ref->label().').', 'balances');
                }
                if ($ref->type === AccountType::Asset) {
                    $lines[] = new JournalLineData($accountId, debit: $amount, memo: 'Saldo awal');
                    $net = Decimal::add($net, $amount);
                } else {
                    $lines[] = new JournalLineData($accountId, credit: $amount, memo: 'Saldo awal');
                    $net = Decimal::sub($net, $amount);
                }
            }
            if (Decimal::cmp($net, '0') > 0) {
                $lines[] = new JournalLineData($equity->id, credit: $net, memo: 'Saldo awal');
            } elseif (Decimal::cmp($net, '0') < 0) {
                $lines[] = new JournalLineData($equity->id, debit: Decimal::neg($net), memo: 'Saldo awal');
            }

            return $this->posting->post(new PostJournal($householdId, $date, 'Saldo awal', 'adjustment', $lines, $userId, $idempotencyKey, sourceType: 'opening_balance'));
        });
    }
}
