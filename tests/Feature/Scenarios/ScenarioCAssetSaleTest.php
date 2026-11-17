<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Assets\Models\Asset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * PRD §19.4 Skenario C, penuh lewat HTTP/API/artisan dengan waktu bergerak: beli laptop → penyusutan dua tahun oleh
 * penjadwal → rekomendasi harga → jual → jurnal pelepasan; neraca dan laba rugi konsisten dengan buku besar.
 */
final class ScenarioCAssetSaleTest extends FeatureTestCase
{
    use ScenarioHelpers;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_skenario_c_beli_susutkan_dua_tahun_rekomendasi_jual_dan_jurnal_pelepasan(): void
    {
        Carbon::setTestNow('2024-01-02 03:00:00');
        $owner = World::user('Pemilik Laptop');
        $household = World::household($owner);
        $h = $household->id;
        $headers = ['X-Household-Id' => $h];

        // Saldo awal bank lewat HTTP, lalu rekening bank.
        $this->actingAs($owner)->post('/finance/accounts', [
            'code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1',
        ])->assertRedirect();
        $bank = $this->acc($h, '1210');
        $this->post('/finance/opening-balance', ['date' => '2024-01-01', 'balances' => [$bank => '30000000']])->assertRedirect();

        // 1. Beli laptop lewat API aset dengan Idempotency-Key: pengiriman ganda tidak menggandakan aset/jurnal.
        $this->forgetAuth();
        Sanctum::actingAs($owner, ['*']);
        $payload = [
            'name' => 'Laptop Kerja', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'),
            'acquisition_date' => '2024-01-15', 'acquisition_cost' => '15000000', 'salvage_value' => '1500000', 'useful_life_months' => 60,
            'depreciation_method' => 'straight_line', 'payment_account_id' => $bank, 'serial_number' => 'SN-LAPTOP-1',
        ];
        Carbon::setTestNow('2024-01-15 10:00:00');
        $first = $this->postJson('/api/v1/assets', $payload, $headers + ['Idempotency-Key' => 'laptop-1'])->assertCreated();
        $second = $this->postJson('/api/v1/assets', $payload, $headers + ['Idempotency-Key' => 'laptop-1'])->assertOk();
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertTrue($second->json('replayed'));
        $this->assertSame(1, Asset::query()->where('household_id', $h)->count());
        $this->assertSame(1, DB::table('transactions')->where('household_id', $h)->where('source_type', 'asset')->count());
        $assetId = (string) $first->json('data.id');
        $this->assertSame('15000000.0000', $this->net($this->acc($h, '1510')));
        $this->assertSame('15000000.0000', $this->net($bank));

        // 2. Dua tahun berlalu: penjadwal bulanan mem-posting penyusutan yang jatuh tempo (idempoten bila diulang).
        Carbon::setTestNow('2026-01-15 02:00:00');
        $this->assertSame(0, Artisan::call('assets:run-depreciation'));
        $posted = DB::table('depreciation_schedules')->where('asset_id', $assetId)->where('status', 'posted')->count();
        $this->assertSame(24, $posted, 'periode Jan 2024 s/d Des 2025');
        $this->assertSame(0, Artisan::call('assets:run-depreciation'));
        $this->assertSame($posted, DB::table('depreciation_schedules')->where('asset_id', $assetId)->where('status', 'posted')->count(), 'idempoten');
        $this->assertSame('5400000.0000', $this->net($this->acc($h, '5830')));
        $this->assertSame('-5400000.0000', $this->net($this->acc($h, '1590')));

        // 3. Rekomendasi harga jual (API dan halaman web) memuat nilai buku Rp9.600.000.
        $this->getJson('/api/v1/assets/'.$assetId.'/price-advice?policy=book_value&as_of=2026-01-15&selling_fee_percent=5&fixed_selling_costs=100000&price=12000000', $headers)
            ->assertOk()->assertJsonPath('data.book_value', '9600000.0000');
        $this->forgetAuth();
        $this->actingAs($owner)->get('/assets/'.$assetId.'/price-advisor?as_of=2026-01-15')->assertOk()->assertSee('Rp 9.600.000');

        // 4. Jual Rp11.000.000 dengan biaya jual Rp100.000 → laba = 11.000.000 − 100.000 − 9.600.000.
        $this->forgetAuth();
        Sanctum::actingAs($owner, ['*']);
        $sale = $this->postJson('/api/v1/assets/'.$assetId.'/dispose', [
            'disposed_on' => '2026-01-15', 'proceeds' => '11000000', 'selling_costs' => '100000', 'proceeds_account_id' => $bank, 'counterparty' => 'Pak Andi',
        ], $headers)->assertCreated();
        $sale->assertJsonPath('data.gain_loss', '1300000.0000')->assertJsonPath('data.book_value_at_disposal', '9600000.0000')->assertJsonPath('data.status', 'sold');

        // 5. Jurnal pelepasan seimbang dan benar per akun.
        $entry = (string) $sale->json('data.journal_entry_id');
        $lines = DB::table('journal_lines')->where('journal_entry_id', $entry)->get();
        $this->assertSame(bcadd((string) $lines->sum('debit'), '0', 4), bcadd((string) $lines->sum('credit'), '0', 4));
        $this->assertSame('0.0000', $this->net($this->acc($h, '1510')));
        $this->assertSame('0.0000', $this->net($this->acc($h, '1590')));
        $this->assertSame('-1300000.0000', $this->net($this->acc($h, '4910')));
        // Bank: 30jt − 15jt (beli) + 11jt (hasil) − 0,1jt (biaya jual, dinetralkan) = 25,9jt
        $this->assertSame('25900000.0000', $this->net($bank));

        // 6. Neraca & laba rugi konsisten dengan buku besar.
        $bs = app(ReportService::class)->balanceSheet($h, '2026-01-31');
        $this->assertTrue($bs['balanced']);
        $this->assertSame('25900000.0000', $bs['total_assets']);
        $this->assertSame('0.0000', collect($bs['assets'])->firstWhere('code', '1510')['own'] ?? '0.0000');
        $is = app(ReportService::class)->incomeStatement($h, '2024-01-01', '2026-01-31');
        // Laba bersih periode = ekuitas bersih − saldo awal = 25,9jt − 30jt = −4,1jt (penyusutan 5,4jt − laba pelepasan 1,3jt)
        $this->assertSame('-4100000.0000', $is['net']);
        $this->assertSame($bs['net_worth'], bcadd('30000000.0000', $is['net'], 4));

        // 7. Aset berstatus terjual; sisa jadwal dilewati; halaman web aset dan neraca dapat dibuka.
        $this->assertSame('sold', Asset::query()->findOrFail($assetId)->status);
        $this->assertSame(0, DB::table('depreciation_schedules')->where('asset_id', $assetId)->where('status', 'scheduled')->count());
        $this->forgetAuth();
        $this->actingAs($owner)->get('/assets/'.$assetId)->assertOk()->assertSee('Pak Andi');
        $this->get('/finance/reports/balance-sheet?as_of=2026-01-31')->assertOk()->assertSee('Rp 25.900.000');
        $this->get('/finance/reports/income-statement?view=custom&from=2024-01-01&to=2026-01-31')->assertOk();
        // Menjalankan penyusutan lagi tidak menyentuh aset terjual.
        Carbon::setTestNow('2026-03-01 02:00:00');
        Artisan::call('assets:run-depreciation');
        $this->assertSame('-1300000.0000', $this->net($this->acc($h, '4910')));
        $this->assertSame('5400000.0000', $this->net($this->acc($h, '5830')));
    }
}
