<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Assets\Application\AssetService;
use App\Modules\Assets\Application\DepreciationRunner;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetCategory;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class AssetAcquisitionTest extends FeatureTestCase
{
    use AssetFixtures;

    public function test_akuisisi_membuat_aset_jurnal_berimbang_tertaut_dan_jadwal(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);

        $asset = $this->newAsset($h->id, $user, $bank);

        $this->assertSame('active', $asset->status);
        $this->assertSame('15000000.0000', $asset->acquisition_cost);
        $this->assertSame('IDR', $asset->currency);
        $this->assertSame($this->acc($h->id, '1510'), $asset->asset_account_id);
        $this->assertSame($this->acc($h->id, '1590'), $asset->accumulated_account_id);

        // Jurnal: Dr 1510 / Cr bank, tipe asset_acquisition, tertaut ke aset.
        $tx = DB::table('transactions')->where('id', $asset->acquisition_transaction_id)->first();
        $this->assertSame('asset_acquisition', $tx->type);
        $this->assertSame('posted', $tx->status);
        $this->assertSame($asset->id, $tx->asset_id);
        $this->assertSame($asset->id, $tx->source_id);
        $lines = DB::table('journal_lines')->where('journal_entry_id', $asset->acquisition_journal_entry_id)->get();
        $this->assertCount(2, $lines);
        $this->assertSame('15000000.0000', bcadd((string) $lines->sum('debit'), '0', 4));
        $this->assertSame('15000000.0000', bcadd((string) $lines->sum('credit'), '0', 4));
        $this->assertSame('15000000.0000', $this->net($this->acc($h->id, '1510')));
        $this->assertSame('85000000.0000', $this->net($bank));

        // Jadwal: 60 baris terjadwal, total = biaya - residu.
        $schedule = DB::table('depreciation_schedules')->where('asset_id', $asset->id)->orderBy('period_no')->get();
        $this->assertCount(60, $schedule);
        $this->assertSame('13500000.0000', bcadd((string) $schedule->sum('amount'), '0', 4));
        $this->assertTrue($schedule->every(fn ($r) => $r->status === 'scheduled'));
        $this->assertSame('1500000.0000', $schedule->last()->book_value_after);
    }

    public function test_akuisisi_membuat_akun_penyusutan_idempoten_dan_pembelian_bukan_beban(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);

        $this->newAsset($h->id, $user, $bank);
        $this->newAsset($h->id, $user, $bank, ['name' => 'Laptop Kedua']);

        foreach (['1590' => ['asset', true, '1000'], '5830' => ['expense', false, '5000'], '4910' => ['income', false, '4000'], '5840' => ['expense', false, '5000']] as $code => [$type, $contra, $parent]) {
            $rows = DB::table('accounts')->where('household_id', $h->id)->where('code', $code)->get();
            $this->assertCount(1, $rows, "akun {$code} tepat satu");
            $this->assertSame($type, $rows[0]->type);
            $this->assertSame($contra, (bool) $rows[0]->is_contra);
            $this->assertSame($this->acc($h->id, $parent), $rows[0]->parent_id);
        }

        $is = app(ReportService::class)->incomeStatement($h->id, '2024-01-01', '2024-12-31');
        $this->assertSame('0.0000', $is['total_expenses'], 'pembelian aset tidak pernah menjadi beban');
    }

    public function test_neraca_menampilkan_aset_bersih_biaya_dikurangi_akumulasi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $this->newAsset($h->id, $user, $bank);
        app(DepreciationRunner::class)->run($h->id, '2024-06-30');   // Jan-Jun 2024 = 6 x 225.000

        $bs = app(ReportService::class)->balanceSheet($h->id, '2024-06-30');
        $assets = collect($bs['assets']);

        $this->assertSame('15000000.0000', $assets->firstWhere('code', '1510')['own']);
        $this->assertSame('-1350000.0000', $assets->firstWhere('code', '1590')['own']);
        $this->assertSame('13650000.0000', bcadd($assets->firstWhere('code', '1510')['own'], $assets->firstWhere('code', '1590')['own'], 4));
        $this->assertSame('98650000.0000', $bs['total_assets']);   // 85jt bank + 15jt - 1,35jt
        $this->assertTrue($bs['balanced']);
    }

    public function test_akuisisi_idempoten_dengan_kunci_yang_sama(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $service = app(AssetService::class);

        [$a, $created] = $service->acquire($h->id, $user->id, $this->laptopData($bank), 'kunci-1');
        [$b, $createdAgain] = $service->acquire($h->id, $user->id, $this->laptopData($bank), 'kunci-1');

        $this->assertTrue($created);
        $this->assertFalse($createdAgain);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, Asset::query()->where('household_id', $h->id)->count());
        $this->assertSame(1, DB::table('transactions')->where('household_id', $h->id)->where('type', 'asset_acquisition')->count());
        $this->assertSame('85000000.0000', $this->net($bank));
    }

    public function test_default_kategori_dipakai_bila_parameter_kosong(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);

        $asset = app(AssetService::class)->acquire($h->id, $user->id, [
            'name' => 'Sepeda Motor', 'category_id' => $this->categoryId('vehicle'), 'acquisition_date' => '2024-02-10',
            'acquisition_cost' => '20000000', 'payment_account_id' => $bank,
        ])[0];

        $this->assertSame(96, $asset->useful_life_months);
        $this->assertSame('declining_balance', $asset->depreciation_method);
        $this->assertSame('3000.0000', bcdiv($asset->salvage_value, '1000', 4));     // 15% x 20jt = 3jt
        $this->assertSame($this->acc($h->id, '1500'), $asset->asset_account_id);
        $this->assertSame('1.5', $asset->declining_factor);
        $this->assertSame(96, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->count());
    }

    public function test_tanah_tidak_disusutkan_dan_tidak_punya_jadwal(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);

        $asset = $this->newAsset($h->id, $user, $bank, ['name' => 'Tanah Kavling', 'category_id' => $this->categoryId('land'), 'acquisition_cost' => '80000000', 'salvage_value' => null, 'useful_life_months' => null]);

        $this->assertFalse($asset->is_depreciable);
        $this->assertSame(0, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->count());
        $this->assertSame($this->acc($h->id, '1530'), $asset->asset_account_id);
        app(DepreciationRunner::class)->run($h->id, '2030-12-31');
        $this->assertSame('80000000.0000', $this->net($this->acc($h->id, '1530')));
    }

    public function test_masukan_tidak_valid_ditolak_dan_tidak_meninggalkan_sisa_data(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [$other, $h2] = $this->ownerWithHousehold('Rumah Lain');
        $bank = $this->fundedBank($h->id, $user);
        $service = app(AssetService::class);

        $customOther = AssetCategory::query()->create(['household_id' => $h2->id, 'key' => 'lain-rumah', 'name' => 'Kategori Rumah Lain', 'default_useful_life_months' => 12]);

        $cases = [
            'residu melebihi biaya' => ['salvage_value' => '20000000'],
            'biaya nol' => ['acquisition_cost' => '0'],
            'biaya negatif' => ['acquisition_cost' => '-5'],
            'biaya bukan angka' => ['acquisition_cost' => 'abc'],
            'kategori rumah tangga lain' => ['category_id' => $customOther->id],
            'kategori fiktif' => ['category_id' => '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa'],
            'umur 0 bulan' => ['useful_life_months' => 0],
            'metode tidak dikenal' => ['depreciation_method' => 'sum_of_years'],
            'tanggal buruk' => ['acquisition_date' => '2024-02-30'],
            'mulai susut sebelum perolehan' => ['depreciation_start' => '2023-01-01'],
            'nama kosong' => ['name' => '   '],
            'kondisi buruk' => ['condition' => 'rusak-berat'],
            'akun bayar tidak ada' => ['payment_account_id' => '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa'],
            'akun bayar = akun aset' => ['payment_account_id' => $this->acc($h->id, '1510')],
            'akun aset beban' => ['asset_account_id' => $this->acc($h->id, '5100')],
            'akun aset kas' => ['asset_account_id' => $bank],
            'akun bayar rumah tangga lain' => ['payment_account_id' => $this->acc($h2->id, '1100')],
        ];
        foreach ($cases as $label => $override) {
            try {
                $service->acquire($h->id, $user->id, $this->laptopData($bank, $override));
                $this->fail("seharusnya ditolak: {$label}");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Asset::query()->count());
        $this->assertSame(0, DB::table('transactions')->where('household_id', $h->id)->where('type', 'asset_acquisition')->count());
        $this->assertSame('100000000.0000', $this->net($bank));
        unset($other);
    }

    public function test_periode_terkunci_menolak_akuisisi_dan_membatalkan_seluruh_transaksi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $this->lockMonth($h->id, $user, '2024-01-01', '2024-01-31');

        try {
            $this->newAsset($h->id, $user, $bank);
            $this->fail('periode terkunci seharusnya menolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('terkunci', $e->getMessage());
        }

        $this->assertSame(0, Asset::query()->count());
        $this->assertSame(0, DB::table('depreciation_schedules')->count());
    }

    public function test_aset_privat_wajib_punya_pemilik_dan_kepemilikan_harus_100_persen(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $spouse = World::member($h, $user, 'member', 'Siti');
        $bank = $this->fundedBank($h->id, $user);
        $service = app(AssetService::class);
        $me = World::personId($user);
        $you = World::personId($spouse);

        foreach ([
            ['classification' => 'private'],
            ['owners' => [['person_id' => $me, 'percent' => '60'], ['person_id' => $you, 'percent' => '30']]],
            ['owners' => [['person_id' => $me, 'percent' => '50'], ['person_id' => $me, 'percent' => '50']]],
            ['owners' => [['person_id' => World::personId(World::user('Orang Luar')), 'percent' => '100']]],
        ] as $override) {
            try {
                $service->acquire($h->id, $user->id, $this->laptopData($bank, $override));
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }

        $asset = $service->acquire($h->id, $user->id, $this->laptopData($bank, ['owners' => [['person_id' => $me, 'percent' => '60'], ['person_id' => $you, 'percent' => '40']]]))[0];
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->assertSame(2, DB::table('asset_owners')->where('asset_id', $asset->id)->count());
    }

    public function test_trigger_database_menolak_total_kepemilikan_bukan_100(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);

        DB::table('asset_owners')->insert(['id' => (string) Str::uuid7(), 'asset_id' => $asset->id, 'person_id' => World::personId($user), 'ownership_percent' => '70', 'created_at' => now(), 'updated_at' => now()]);

        $this->expectException(QueryException::class);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_constraint_database_menjaga_enum_dan_nilai(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);

        foreach ([
            ['status' => 'hilang'], ['salvage_value' => '99999999999'], ['acquisition_cost' => '-1'], ['depreciation_method' => 'acak'], ['classification' => 'rahasia'],
        ] as $bad) {
            DB::beginTransaction();
            try {
                DB::table('assets')->where('id', $asset->id)->update($bad);
                $this->fail('constraint seharusnya menolak '.json_encode($bad));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
            DB::rollBack();
        }
    }

    public function test_revisi_estimasi_penyusutan_prospektif_tidak_mengubah_riwayat_posted(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        app(DepreciationRunner::class)->run($h->id, '2024-12-31');   // 12 baris posted (2,7jt)

        app(AssetService::class)->reviseDepreciation($h->id, $user->id, $asset->id, ['useful_life_months' => 48, 'salvage_value' => '1000000']);

        $rows = DB::table('depreciation_schedules')->where('asset_id', $asset->id)->orderBy('period_no')->get();
        $this->assertCount(48, $rows);
        $this->assertSame(12, $rows->where('status', 'posted')->count());
        $this->assertSame('2700000.0000', bcadd((string) $rows->where('status', 'posted')->sum('amount'), '0', 4));
        $this->assertSame('1000000.0000', $rows->last()->book_value_after);
        // Total seluruh jadwal tetap = biaya - residu baru.
        $this->assertSame('14000000.0000', bcadd((string) $rows->sum('amount'), '0', 4));
        $this->assertSame(48, Asset::query()->findOrFail($asset->id)->useful_life_months);

        $this->expectException(DomainRuleViolation::class);   // umur baru tidak boleh <= periode yang sudah diposting
        app(AssetService::class)->reviseDepreciation($h->id, $user->id, $asset->id, ['useful_life_months' => 12]);
    }
}
