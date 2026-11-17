<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Accounting\Application\ReportService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Rumah tangga bermata uang dasar USD (dengan sen): keuangan, aset (penyusutan berdesimal), pelepasan, laporan, dan
 * dasbor tetap benar, seimbang, dan tidak memakai format Rupiah.
 */
final class NonRupiahHouseholdTest extends FeatureTestCase
{
    use ScenarioHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_rumah_tangga_usd_dengan_sen_dari_pembelian_sampai_penjualan_aset(): void
    {
        Carbon::setTestNow('2025-01-10 03:00:00');
        $owner = World::user('Owner Dollar');
        $this->actingAs($owner)->post('/households', ['name' => 'Dollar Family', 'country_code' => 'US', 'base_currency' => 'USD', 'timezone' => 'America/New_York'])->assertRedirect();
        $h = (string) DB::table('households')->where('name', 'Dollar Family')->value('id');
        $this->assertSame('USD', trim((string) DB::table('households')->where('id', $h)->value('base_currency')));

        $this->post('/finance/accounts', ['code' => '1210', 'name' => 'Checking', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1'])->assertSessionHasNoErrors();
        $bank = $this->acc($h, '1210');
        $this->post('/finance/opening-balance', ['date' => '2025-01-01', 'balances' => [$bank => '5000.55']])->assertSessionHasNoErrors();
        $this->post('/finance/transactions', ['type' => 'income', 'occurred_on' => '2025-01-05', 'description' => 'Salary', 'amount' => '3200.10', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h, '4100'), 'post' => '1'])->assertSessionHasNoErrors();
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => '2025-01-06', 'description' => 'Groceries', 'amount' => '123.45', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'post' => '1'])->assertSessionHasNoErrors();

        // Aset dengan biaya berdesimal yang tidak habis dibagi masa manfaat (pembulatan penyusutan harus menutup tepat).
        $this->post('/assets', [
            'name' => 'Laptop', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'),
            'acquisition_date' => '2025-01-08', 'acquisition_cost' => '1499.99', 'salvage_value' => '99.99', 'useful_life_months' => 7, 'payment_account_id' => $bank,
        ])->assertSessionHasNoErrors();
        $assetId = (string) DB::table('assets')->where('household_id', $h)->value('id');
        $this->assertSame(7, DB::table('depreciation_schedules')->where('asset_id', $assetId)->count());
        $this->assertSame('1400.0000', bcadd((string) DB::table('depreciation_schedules')->where('asset_id', $assetId)->sum('amount'), '0', 4), 'total penyusutan = biaya − residu, tepat');

        // Enam bulan kemudian: penjadwal memposting; jual dengan harga berdesimal.
        Carbon::setTestNow('2025-07-20 03:00:00');
        Artisan::call('assets:run-depreciation');
        $this->assertSame(6, DB::table('depreciation_schedules')->where('asset_id', $assetId)->where('status', 'posted')->count());
        $this->post('/assets/'.$assetId.'/dispose', ['disposed_on' => '2025-07-19', 'proceeds' => '412.33', 'proceeds_account_id' => $bank])->assertSessionHasNoErrors();
        $this->assertSame('sold', DB::table('assets')->where('id', $assetId)->value('status'));

        // Neraca seimbang dan konsisten; laba rugi memuat penyusutan dan rugi/laba pelepasan.
        $bs = app(ReportService::class)->balanceSheet($h, '2025-07-31');
        $this->assertTrue($bs['balanced']);
        $this->assertSame('6989.5400', $bs['total_assets']);
        $this->assertSame('6989.5400', $bs['net_worth']);
        $is = app(ReportService::class)->incomeStatement($h, '2025-01-01', '2025-07-31');
        $this->assertSame('1988.9900', $is['net'], 'laba = kekayaan akhir − saldo awal (sen tidak hilang oleh pembulatan)');

        // Halaman dan dasbor: mata uang USD, bukan Rupiah.
        $this->get('/finance/reports/balance-sheet?as_of=2025-07-31')->assertOk()->assertSee('USD')->assertDontSee('Rp ');
        $this->get('/finance')->assertOk()->assertSee('USD')->assertDontSee('Rp ');
        $this->get('/assets')->assertOk()->assertDontSee('Rp ');
        $this->get('/')->assertOk()->assertDontSee('Rp ');
        $this->get('/assets/'.$assetId.'/price-advisor')->assertOk();
    }
}
