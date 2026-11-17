<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Assets\Application\DepreciationRunner;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Integritas lintas modul Aset ↔ Akuntansi: jurnal yang dihasilkan modul Aset (perolehan, penyusutan, pelepasan) dan
 * pembelian yang sudah didaftarkan sebagai aset tidak boleh di-void lewat Keuangan sehingga buku besar menyimpang dari
 * registri aset (nilai buku di register ≠ saldo akun aset di neraca).
 */
final class AssetLedgerConsistencyTest extends FeatureTestCase
{
    use ScenarioHelpers;

    /** @return array{0: User, 1: string, 2: string, 3: string} */
    private function world(): array
    {
        $owner = World::user('Pemilik Aset');
        $h = World::household($owner)->id;
        $this->actingAs($owner)->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1'])->assertSessionHasNoErrors();
        $bank = $this->acc($h, '1210');
        $this->post('/finance/opening-balance', ['date' => '2025-01-01', 'balances' => [$bank => '30000000']])->assertSessionHasNoErrors();
        $this->post('/assets', [
            'name' => 'Laptop', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'),
            'acquisition_date' => '2025-02-01', 'acquisition_cost' => '12000000', 'useful_life_months' => 48, 'salvage_value' => '0', 'payment_account_id' => $bank,
        ])->assertSessionHasNoErrors();
        $assetId = (string) DB::table('assets')->where('household_id', $h)->value('id');

        return [$owner, $h, $bank, $assetId];
    }

    public function test_void_jurnal_perolehan_aset_ditolak_dan_register_tetap_sejalan_dengan_neraca(): void
    {
        [$owner, $h, $bank, $assetId] = $this->world();
        $acquisitionTx = (string) DB::table('assets')->where('id', $assetId)->value('acquisition_transaction_id');
        $this->assertNotSame('', $acquisitionTx);

        $response = $this->post('/finance/transactions/'.$acquisitionTx.'/void', ['reason' => 'salah catat']);
        $response->assertSessionHasErrors();
        $this->assertSame('posted', DB::table('transactions')->where('id', $acquisitionTx)->value('status'));
        $this->assertSame(0, DB::table('journal_entries')->where('transaction_id', $acquisitionTx)->whereNotNull('reversal_of_id')->count());
        $this->assertSame('12000000.0000', $this->net($this->acc($h, '1510')), 'saldo akun aset tetap sama dengan biaya perolehan di register');
        $this->assertSame('active', DB::table('assets')->where('id', $assetId)->value('status'));

        // Juga lewat API.
        $this->forgetAuth();
        Sanctum::actingAs($owner, ['*']);
        $this->postJson('/api/v1/finance/transactions/'.$acquisitionTx.'/void', ['reason' => 'salah catat'], ['X-Household-Id' => $h])->assertStatus(422);
        $this->assertSame('12000000.0000', $this->net($this->acc($h, '1510')));
    }

    public function test_void_jurnal_penyusutan_dan_pelepasan_ditolak(): void
    {
        [$owner, $h, $bank, $assetId] = $this->world();
        app(DepreciationRunner::class)->run($h, '2025-06-30', $owner->id);
        $depreciationTx = (string) DB::table('depreciation_schedules as d')->join('journal_entries as e', 'e.id', '=', 'd.journal_entry_id')->where('d.asset_id', $assetId)->value('e.transaction_id');
        $this->assertNotSame('', $depreciationTx);

        $this->post('/finance/transactions/'.$depreciationTx.'/void', ['reason' => 'koreksi'])->assertSessionHasErrors();
        $this->assertSame('posted', DB::table('transactions')->where('id', $depreciationTx)->value('status'));

        $this->post('/assets/'.$assetId.'/dispose', ['disposed_on' => '2025-06-30', 'proceeds' => '9000000', 'proceeds_account_id' => $bank])->assertSessionHasNoErrors();
        $disposalTx = (string) DB::table('asset_disposals')->where('asset_id', $assetId)->value('transaction_id');
        $this->post('/finance/transactions/'.$disposalTx.'/void', ['reason' => 'koreksi'])->assertSessionHasErrors();
        $this->assertSame('posted', DB::table('transactions')->where('id', $disposalTx)->value('status'));
        $this->assertSame('sold', DB::table('assets')->where('id', $assetId)->value('status'));
        $this->assertSame('0.0000', $this->net($this->acc($h, '1510')));
        $this->assertTrue(app(ReportService::class)->balanceSheet($h, '2025-12-31')['balanced']);
    }

    public function test_void_pembelian_yang_sudah_didaftarkan_sebagai_aset_ditolak(): void
    {
        [$owner, $h, $bank] = $this->world();
        $this->post('/finance/transactions', ['type' => 'purchase', 'occurred_on' => '2025-03-10', 'description' => 'Mesin cuci', 'amount' => '4500000', 'from_account_id' => $bank, 'to_account_id' => $this->acc($h, '1510'), 'post' => '1'])->assertSessionHasNoErrors();
        $tx = (string) DB::table('transactions')->where('description', 'Mesin cuci')->value('id');
        $this->post('/assets/register', ['transaction_id' => $tx, 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id')])->assertSessionHasNoErrors();
        $assetCost = '16500000.0000';
        $this->assertSame($assetCost, $this->net($this->acc($h, '1510')));

        $this->post('/finance/transactions/'.$tx.'/void', ['reason' => 'salah'])->assertSessionHasErrors();
        $this->assertSame($assetCost, $this->net($this->acc($h, '1510')), 'register aset (16,5jt) dan buku besar tetap sama');

        // Pembelian biasa yang BELUM didaftarkan tetap dapat di-void (tidak diblokir berlebihan).
        $this->post('/finance/transactions', ['type' => 'purchase', 'occurred_on' => '2025-03-11', 'description' => 'Kulkas', 'amount' => '3000000', 'from_account_id' => $bank, 'to_account_id' => $this->acc($h, '1510'), 'post' => '1'])->assertSessionHasNoErrors();
        $fridge = (string) DB::table('transactions')->where('description', 'Kulkas')->value('id');
        $this->post('/finance/transactions/'.$fridge.'/void', ['reason' => 'salah'])->assertSessionHasNoErrors();
        $this->assertSame('voided', DB::table('transactions')->where('id', $fridge)->value('status'));
    }
}
