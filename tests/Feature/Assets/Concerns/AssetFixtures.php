<?php

declare(strict_types=1);

namespace Tests\Feature\Assets\Concerns;

use App\Modules\Accounting\Application\AccountService;
use App\Modules\Accounting\Application\PeriodService;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Contracts\JournalPoster;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Data\PostedJournal;
use App\Modules\Accounting\Data\PostJournal;
use App\Modules\Assets\Application\AssetService;
use App\Modules\Assets\Models\Asset;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\World;

/** Pembantu skenario aset: rumah tangga + COA bawaan, rekening bank berisi dana, aset cepat, saldo akun dari jurnal. */
trait AssetFixtures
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

    protected function categoryId(string $key = 'electronics'): string
    {
        return (string) DB::table('asset_categories')->whereNull('household_id')->where('key', $key)->value('id');
    }

    /** Rekening bank (aset kas) berisi dana awal lewat jurnal pemasukan. */
    protected function fundedBank(string $householdId, User $user, string $amount = '100000000', string $date = '2023-01-02'): string
    {
        $bank = app(AccountService::class)->create($householdId, $user->id, [
            'code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($householdId, '1200'), 'is_cash' => true,
        ])->id;
        app(JournalPoster::class)->post(new PostJournal($householdId, $date, 'Dana awal', 'income', [
            new JournalLineData($bank, debit: $amount), new JournalLineData($this->acc($householdId, '4100'), credit: $amount),
        ], $user->id));

        return $bank;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function laptopData(string $bank, array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Laptop Kerja', 'category_id' => $this->categoryId('electronics'), 'acquisition_date' => '2024-01-15',
            'acquisition_cost' => '15000000', 'salvage_value' => '1500000', 'useful_life_months' => 60, 'depreciation_method' => 'straight_line',
            'payment_account_id' => $bank, 'serial_number' => 'SN-001',
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    protected function newAsset(string $householdId, User $user, string $bank, array $overrides = [], ?string $key = null): Asset
    {
        return app(AssetService::class)->acquire($householdId, $user->id, $this->laptopData($bank, $overrides), $key)[0];
    }

    /** Transaksi pembelian aset (tipe purchase ke akun aset non-kas) yang diposting lewat Accounting. */
    protected function postedPurchase(string $householdId, User $user, string $bank, string $amount = '4500000', string $toCode = '1510', string $date = '2026-03-10', string $description = 'Mesin cuci'): PostedJournal
    {
        $svc = app(TransactionService::class);
        $tx = $svc->create($householdId, $user->id, [
            'type' => 'purchase', 'occurred_on' => $date, 'description' => $description, 'amount' => $amount,
            'from_account_id' => $bank, 'to_account_id' => $this->acc($householdId, $toCode),
        ], null)[0];

        return $svc->post($householdId, $tx->id, $user->id, true);
    }

    protected function postedExpense(string $householdId, User $user, string $bank, string $amount = '250000', string $date = '2026-03-12'): PostedJournal
    {
        $svc = app(TransactionService::class);
        $tx = $svc->create($householdId, $user->id, [
            'type' => 'expense', 'occurred_on' => $date, 'description' => 'Servis', 'amount' => $amount,
            'from_account_id' => $bank, 'category_account_id' => $this->acc($householdId, '5820'),
        ], null)[0];

        return $svc->post($householdId, $tx->id, $user->id, true);
    }

    /** Saldo (debit − kredit) sebuah akun langsung dari jurnal. */
    protected function net(string $accountId): string
    {
        return bcadd((string) DB::table('journal_lines')->where('account_id', $accountId)->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) as n')->value('n'), '0', 4);
    }

    protected function lockMonth(string $householdId, User $user, string $start, string $end, string $name = 'Periode uji'): void
    {
        $periods = app(PeriodService::class);
        $period = $periods->create($householdId, $user->id, $name, $start, $end);
        $periods->lock($householdId, $period->id, $user->id);
    }

    /** @return array<string, string> */
    protected function apiHeaders(string $householdId, ?string $key = null): array
    {
        return ['X-Household-Id' => $householdId] + ($key !== null ? ['Idempotency-Key' => $key] : []);
    }
}
