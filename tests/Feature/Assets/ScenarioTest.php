<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Assets\Application\DepreciationRunner;
use App\Modules\Assets\Application\PriceAdvisorService;
use App\Modules\Assets\Models\Asset;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** PRD §19.4 Skenario A (bagian aset) dan Skenario C (penjualan aset), lewat antarmuka web. */
final class ScenarioTest extends FeatureTestCase
{
    use AssetFixtures;

    public function test_skenario_a_beli_peralatan_daftarkan_sebagai_aset_lihat_neraca(): void
    {
        $user = World::user('Budi Suami');
        $this->actingAs($user)->post('/households', ['name' => 'Keluarga Budi', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta'])->assertRedirect();
        $h = (string) DB::table('households')->where('name', 'Keluarga Budi')->value('id');
        $bank = $this->fundedBank($h, $user, '12000000', '2026-03-01');

        // Membeli peralatan: transaksi Pembelian ke 1510 Elektronik (bukan beban).
        $this->post('/finance/transactions', [
            'type' => 'purchase', 'occurred_on' => '2026-03-10', 'description' => 'Mesin cuci', 'amount' => '4500000',
            'from_account_id' => $bank, 'to_account_id' => $this->acc($h, '1510'), 'post' => '1',
        ])->assertRedirect();
        $txId = (string) DB::table('transactions')->where('household_id', $h)->where('description', 'Mesin cuci')->value('id');
        $this->assertNull(DB::table('transactions')->where('id', $txId)->value('asset_id'));

        // "Register as Asset" (halaman membaca ringkasan transaksi).
        $this->get('/assets/create?mode=register&transaction='.$txId)->assertOk()->assertSee('Mesin cuci')->assertSee('Rp 4.500.000');
        $this->post('/assets/register', [
            'transaction_id' => $txId, 'category_id' => $this->categoryId('electronics'), 'name' => 'Mesin cuci',
        ])->assertRedirect();
        $asset = Asset::query()->where('household_id', $h)->firstOrFail();
        $this->assertSame($asset->id, DB::table('transactions')->where('id', $txId)->value('asset_id'));
        $this->assertSame(1, DB::table('journal_entries')->where('transaction_id', $txId)->count(), 'tidak ada jurnal ganda');

        // Neraca: aset bersih muncul; belum ada beban selain nol.
        $bs = app(ReportService::class)->balanceSheet($h, '2026-03-31');
        $this->assertSame('4500000.0000', collect($bs['assets'])->firstWhere('code', '1510')['own']);
        $this->assertSame('12000000.0000', $bs['total_assets']);   // 7,5jt bank + 4,5jt aset
        $this->assertTrue($bs['balanced']);
        $this->get('/finance/reports/balance-sheet?date=2026-03-31')->assertOk()->assertSee('Elektronik');
        $this->get('/assets')->assertOk()->assertSee('Mesin cuci')->assertSee('Rp 4.500.000');
        $this->get('/assets/'.$asset->id)->assertOk()->assertSee('Jadwal penyusutan');
    }

    public function test_skenario_c_beli_laptop_susutkan_dua_tahun_minta_rekomendasi_jual_dan_verifikasi_jurnal(): void
    {
        [$user, $household] = $this->ownerWithHousehold();
        $h = $household->id;
        $bank = $this->fundedBank($h, $user);
        $this->actingAs($user);

        // 1. Beli laptop Rp15.000.000 (umur 5 tahun, residu 1,5 juta, garis lurus) lewat formulir akuisisi.
        $this->post('/assets', $this->laptopData($bank, ['name' => 'Laptop Kerja', 'idempotency_key' => 'k-laptop']))->assertRedirect();
        $asset = Asset::query()->where('household_id', $h)->firstOrFail();
        $this->assertSame('15000000.0000', $this->net($this->acc($h, '1510')));

        // 2. Penyusutan dua tahun diposting.
        $report = app(DepreciationRunner::class)->run($h, '2025-12-31');
        $this->assertSame(24, $report['posted']);
        $this->assertSame('5400000.0000', $this->net($this->acc($h, '5830')));
        $this->assertSame('-5400000.0000', $this->net($this->acc($h, '1590')));

        // 3. Rekomendasi harga jual: nilai buku dan nilai pasar terpisah; harga minimum memuat biaya jual.
        $page = $this->get('/assets/'.$asset->id.'/price-advisor?policy=book_value&as_of=2025-12-31&selling_fee_percent=5&fixed_selling_costs=100000&negotiation_margin_percent=10&price=12000000');
        $page->assertOk()->assertSee('A. Nilai buku akuntansi')->assertSee('B. Estimasi nilai pasar')->assertSee('C. Harga jual minimum')->assertSee('Rp 9.600.000')->assertSee('Rp 10.210.526');
        $advice = app(PriceAdvisorService::class)->advise($asset->refresh(), [
            'policy' => 'book_value', 'as_of' => '2025-12-31', 'selling_fee_percent' => '5', 'fixed_selling_costs' => '100000', 'price' => '12000000',
        ])['advice'];
        $this->assertSame('9600000.0000', $advice->bookValue);
        $this->assertNotSame($advice->bookValue, $advice->estimatedMarketValue);
        $this->assertSame('10210526.3200', $advice->recommendedMinimumPrice);

        // 4. Pelepasan: pratinjau jurnal lalu posting penjualan di harga Rp11.000.000.
        $query = ['disposed_on' => '2026-01-20', 'proceeds' => '11000000', 'proceeds_account_id' => $bank, 'counterparty' => 'Pak Andi'];
        $this->get('/assets/'.$asset->id.'/dispose?'.http_build_query($query))->assertOk()->assertSee('Pratinjau')->assertSee('4910')->assertSee('Rp 1.400.000');
        $this->post('/assets/'.$asset->id.'/dispose', $query)->assertRedirect(route('assets.show', $asset->id));

        // 5. Verifikasi jurnal pelepasan dan saldo akun.
        $disposal = DB::table('asset_disposals')->where('asset_id', $asset->id)->first();
        $this->assertSame('1400000.0000', bcadd((string) $disposal->gain_loss, '0', 4));
        $lines = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.journal_entry_id', $disposal->journal_entry_id)
            ->orderBy('l.line_no')->get(['a.code', 'l.debit', 'l.credit'])
            ->map(fn ($r) => [$r->code, bcadd((string) $r->debit, '0', 4), bcadd((string) $r->credit, '0', 4)])->all();
        $this->assertSame([
            ['1210', '11000000.0000', '0.0000'], ['1590', '5400000.0000', '0.0000'],
            ['1510', '0.0000', '15000000.0000'], ['4910', '0.0000', '1400000.0000'],
        ], $lines);
        $this->assertSame('sold', Asset::query()->findOrFail($asset->id)->status);
        $this->assertSame('0.0000', $this->net($this->acc($h, '1510')));
        $this->assertSame('0.0000', $this->net($this->acc($h, '1590')));
        $this->assertSame('-1400000.0000', $this->net($this->acc($h, '4910')));
        $this->assertSame('96000000.0000', $this->net($bank));
        $this->assertSame(36, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->where('status', 'skipped')->count());
        $this->get('/assets/'.$asset->id)->assertOk()->assertSee('Pelepasan aset')->assertSee('Pak Andi');

        // 6. Penjualan kedua kali ditolak.
        $this->post('/assets/'.$asset->id.'/dispose', $query)->assertSessionHasErrors();
        $this->assertSame(1, DB::table('asset_disposals')->where('asset_id', $asset->id)->count());
    }
}
