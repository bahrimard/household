<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting\Concerns;

use App\Modules\Accounting\Application\AccountService;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Data\PostedJournal;
use App\Modules\Accounting\Models\Transaction;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\World;

/** Pembantu skenario keuangan: rumah tangga dengan COA bawaan, akun bank, dan transaksi cepat. */
trait FinanceFixtures
{
    /** @return array{0: User, 1: Household} */
    protected function ownerWithHousehold(string $name = 'Budi Pemilik'): array
    {
        $user = World::user($name);

        return [$user, World::household($user)];
    }

    protected function acc(string $householdId, string $code): string
    {
        return (string) DB::table('accounts')->where('household_id', $householdId)->where('code', $code)->value('id');
    }

    /** Buat rekening bank (aset kas) di bawah 1200. */
    protected function bank(string $householdId, User $user, string $code = '1210', string $name = 'Bank BCA'): string
    {
        return app(AccountService::class)->create($householdId, $user->id, [
            'code' => $code, 'name' => $name, 'type' => 'asset', 'parent_id' => $this->acc($householdId, '1200'), 'is_cash' => true,
        ])->id;
    }

    /** @param  array<string, mixed>  $data */
    protected function draftTx(string $householdId, User $user, array $data, ?string $key = null): Transaction
    {
        $data += ['occurred_on' => '2026-03-05', 'description' => 'Transaksi uji'];

        return app(TransactionService::class)->create($householdId, $user->id, $data, $key)[0];
    }

    /** @param  array<string, mixed>  $data */
    protected function postedTx(string $householdId, User $user, array $data, ?string $key = null): PostedJournal
    {
        $tx = $this->draftTx($householdId, $user, $data, $key);

        return app(TransactionService::class)->post($householdId, $tx->id, $user->id, true);
    }

    protected function income(string $householdId, User $user, string $bankId, string $amount, string $date = '2026-03-05', string $category = '4100'): PostedJournal
    {
        return $this->postedTx($householdId, $user, [
            'type' => 'income', 'amount' => $amount, 'occurred_on' => $date, 'description' => 'Gaji',
            'to_account_id' => $bankId, 'category_account_id' => $this->acc($householdId, $category),
        ]);
    }

    protected function expense(string $householdId, User $user, string $fromId, string $amount, string $date = '2026-03-06', string $category = '5100', ?string $personId = null): PostedJournal
    {
        return $this->postedTx($householdId, $user, [
            'type' => 'expense', 'amount' => $amount, 'occurred_on' => $date, 'description' => 'Belanja',
            'from_account_id' => $fromId, 'category_account_id' => $this->acc($householdId, $category), 'person_id' => $personId,
        ]);
    }

    /** Saldo (debit − kredit) sebuah akun langsung dari jurnal. */
    protected function net(string $accountId): string
    {
        return bcadd((string) DB::table('journal_lines')->where('account_id', $accountId)->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) as n')->value('n'), '0', 4);
    }
}
