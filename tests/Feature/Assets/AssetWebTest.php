<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Accounting\Application\AccountService;
use App\Modules\Assets\Application\AssetService;
use App\Modules\Assets\Application\DepreciationRunner;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetCategory;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class AssetWebTest extends FeatureTestCase
{
    use AssetFixtures;

    private function fileContent(TestResponse $response): string
    {
        $base = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $base);

        return (string) file_get_contents($base->getFile()->getPathname());
    }

    public function test_semua_halaman_aset_dapat_dibuka_pemilik(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $asset = $this->newAsset($h->id, $user, $this->fundedBank($h->id, $user));

        foreach ([
            '/assets', '/assets/create', '/assets/create?mode=register', '/assets/categories', "/assets/{$asset->id}", "/assets/{$asset->id}/price-advisor",
            "/assets/{$asset->id}/dispose", '/assets/reports/register', '/assets/reports/schedule', '/assets/reports/by-category', '/reports', '/',
        ] as $url) {
            $this->actingAs($user)->get($url)->assertOk();
            app('auth')->forgetGuards();
        }
    }

    public function test_tambah_aset_lewat_formulir_membuat_aset_jurnal_dan_jadwal(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $this->actingAs($user);

        $this->post('/assets', $this->laptopData($bank, ['idempotency_key' => 'form-1', 'description' => 'Laptop kantor', 'owner_percent' => [World::personId($user) => '100']]))->assertRedirect();
        $asset = Asset::query()->where('household_id', $h->id)->firstOrFail();
        $this->assertSame('Laptop Kerja', $asset->name);
        $this->assertSame(60, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->count());
        $this->assertSame(1, DB::table('asset_owners')->where('asset_id', $asset->id)->count());
        $this->get("/assets/{$asset->id}")->assertOk()->assertSee('Laptop Kerja')->assertSee('Rp 15.000.000')->assertSee('Transaksi perolehan');

        // Kirim ulang dengan kunci yang sama tidak menggandakan aset.
        $this->post('/assets', $this->laptopData($bank, ['idempotency_key' => 'form-1']))->assertRedirect();
        $this->assertSame(1, Asset::query()->count());
    }

    public function test_formulir_menolak_masukan_tidak_valid(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $this->actingAs($user);

        $this->post('/assets', $this->laptopData($bank, ['acquisition_cost' => 'banyak']))->assertSessionHasErrors('acquisition_cost');
        $this->post('/assets', $this->laptopData($bank, ['name' => str_repeat('a', 151)]))->assertSessionHasErrors('name');
        $this->post('/assets', $this->laptopData($bank, ['acquisition_date' => '15-01-2024']))->assertSessionHasErrors('acquisition_date');
        $this->post('/assets', $this->laptopData($bank, ['category_id' => 'bukan-uuid']))->assertSessionHasErrors('category_id');
        $this->post('/assets', $this->laptopData($bank, ['depreciation_method' => 'acak']))->assertSessionHasErrors('depreciation_method');
        $this->post('/assets', $this->laptopData($bank, ['salvage_value' => '99999999']))->assertSessionHasErrors('salvage_value');
        $this->post('/assets', $this->laptopData($bank, ['owner_percent' => [World::personId($user) => '80']]))->assertSessionHasErrors('owners');
        $this->assertSame(0, Asset::query()->count());
    }

    public function test_ubah_data_pemilik_dan_revisi_lewat_web(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $spouse = World::member($h, $user, 'member', 'Siti');
        $asset = $this->newAsset($h->id, $user, $this->fundedBank($h->id, $user));
        $this->actingAs($user);

        $this->put("/assets/{$asset->id}", ['name' => 'Laptop Baru', 'location' => 'Ruang kerja', 'condition' => 'excellent', 'classification' => 'shared'])->assertRedirect();
        $fresh = Asset::query()->findOrFail($asset->id);
        $this->assertSame('Laptop Baru', $fresh->name);
        $this->assertSame('excellent', $fresh->condition);
        $this->put("/assets/{$asset->id}", ['classification' => 'private'])->assertSessionHasErrors('classification');   // belum ada pemilik

        $me = World::personId($user);
        $you = World::personId($spouse);
        $this->put("/assets/{$asset->id}/owners", ['owner_percent' => [$me => '70', $you => '30']])->assertRedirect();
        $this->assertSame(2, DB::table('asset_owners')->where('asset_id', $asset->id)->count());
        $this->put("/assets/{$asset->id}/owners", ['owner_percent' => [$me => '70', $you => '20']])->assertSessionHasErrors('owners');
        $this->assertSame(2, DB::table('asset_owners')->where('asset_id', $asset->id)->count(), 'gagal tidak mengubah kepemilikan');
        $this->get("/assets/{$asset->id}")->assertOk()->assertSee('Siti');

        $this->post("/assets/{$asset->id}/revise", ['useful_life_months' => 72, 'salvage_value' => '1000000', 'depreciation_method' => 'straight_line'])->assertRedirect();
        $this->assertSame(72, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->count());
    }

    public function test_valuasi_dan_pemeliharaan_lewat_web(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        $expense = $this->postedExpense($h->id, $user, $bank, '250000');
        $this->actingAs($user);

        $this->post("/assets/{$asset->id}/valuations", ['valued_on' => '2025-06-01', 'type' => 'market', 'amount' => '8000000', 'source' => 'Marketplace'])->assertRedirect();
        $this->post("/assets/{$asset->id}/valuations", ['valued_on' => '2025-06-01', 'type' => 'saham', 'amount' => '1'])->assertSessionHasErrors('type');
        $this->post("/assets/{$asset->id}/valuations", ['valued_on' => '2020-01-01', 'type' => 'market', 'amount' => '1'])->assertSessionHasErrors();   // sebelum perolehan
        $this->assertSame(1, DB::table('asset_valuations')->where('asset_id', $asset->id)->count());
        // Valuasi tidak mengubah buku besar.
        $this->assertSame('15000000.0000', $this->net($this->acc($h->id, '1510')));

        $this->post("/assets/{$asset->id}/maintenance", ['performed_on' => '2025-07-01', 'description' => 'Ganti baterai', 'cost' => '500000', 'vendor' => 'Toko A', 'next_due_on' => '2026-07-01'])->assertRedirect();
        $this->post("/assets/{$asset->id}/maintenance", ['performed_on' => '2025-08-01', 'description' => 'Servis (tertaut)', 'transaction_id' => $expense->transactionId])->assertRedirect();
        $linked = DB::table('asset_maintenance_records')->where('asset_id', $asset->id)->where('transaction_id', $expense->transactionId)->first();
        $this->assertSame('250000.0000', bcadd((string) $linked->cost, '0', 4), 'biaya diambil dari transaksi tertaut');
        $this->post("/assets/{$asset->id}/maintenance", ['performed_on' => '2025-08-01', 'description' => 'Tautan palsu', 'transaction_id' => '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa'])->assertSessionHasErrors('transaction_id');
        $this->get("/assets/{$asset->id}")->assertOk()->assertSee('Ganti baterai')->assertSee('Marketplace');

        // Valuasi pasar memengaruhi estimasi nilai pasar di asisten harga (bukan nilai buku).
        $this->get("/assets/{$asset->id}/price-advisor?as_of=2025-12-31")->assertOk()->assertSee('Dari valuasi terakhir');
    }

    public function test_ekspor_register_dan_jadwal_xlsx_csv_pdf(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $asset = $this->newAsset($h->id, $user, $this->fundedBank($h->id, $user));
        $this->newAsset($h->id, $user, $this->fundedBank2($h->id, $user), ['name' => '=cmd|calc']);
        $this->actingAs($user);

        $csv = $this->fileContent($this->get('/assets/reports/register?format=csv'));
        $this->assertStringContainsString('Laptop Kerja', $csv);
        $this->assertStringContainsString('Nilai buku', $csv);
        $this->assertStringContainsString("'=cmd|calc", $csv, 'formula injection dinetralkan');

        $xlsx = $this->get('/assets/reports/register?format=xlsx');
        $xlsx->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringStartsWith('PK', $this->fileContent($xlsx));

        $pdf = $this->get('/assets/reports/register?format=pdf');
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());

        $schedule = $this->fileContent($this->get('/assets/reports/schedule?format=csv'));
        $this->assertStringContainsString('Laptop Kerja', $schedule);
        $this->assertCount(121, array_filter(explode("\n", trim($schedule))), '2 aset x 60 periode + header');
        $one = $this->fileContent($this->get("/assets/{$asset->id}/schedule/export?format=csv"));
        $this->assertCount(61, array_filter(explode("\n", trim($one))));
        $this->get('/assets/reports/register?format=docx')->assertSessionHasErrors('format');
    }

    /** Rekening bank kedua (kode berbeda) agar fixture tidak bentrok. */
    private function fundedBank2(string $householdId, User $user): string
    {
        return app(AccountService::class)->create($householdId, $user->id, [
            'code' => '1220', 'name' => 'Bank Mandiri', 'type' => 'asset', 'parent_id' => $this->acc($householdId, '1200'), 'is_cash' => true,
        ])->id;
    }

    public function test_kategori_bawaan_dan_kategori_rumah_tangga(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $this->actingAs($user);

        $this->get('/assets/categories')->assertOk()->assertSee('Elektronik')->assertSee('Tanah (tidak disusutkan)')->assertSee('Perhiasan')->assertSee('Kendaraan');
        $this->post('/assets/categories', ['name' => 'Alat Musik', 'default_useful_life_months' => 120, 'default_method' => 'straight_line', 'salvage_percent' => '5', 'market_decay_percent' => '8', 'default_asset_account_code' => '1900', 'is_depreciable' => '1'])->assertRedirect();
        $custom = AssetCategory::query()->where('household_id', $h->id)->firstOrFail();
        $this->assertSame('1900', $custom->default_asset_account_code);

        $asset = app(AssetService::class)->acquire($h->id, $user->id, $this->laptopData($bank, ['category_id' => $custom->id, 'useful_life_months' => null, 'salvage_value' => null, 'depreciation_method' => null]))[0];
        $this->assertSame(120, $asset->useful_life_months);
        $this->assertSame($this->acc($h->id, '1900'), $asset->asset_account_id);

        $this->post("/assets/categories/{$custom->id}/toggle")->assertSessionHasErrors();      // masih dipakai aset aktif
        $builtin = (string) $this->categoryId('vehicle');
        $this->post("/assets/categories/{$builtin}/toggle")->assertSessionHasErrors();          // kategori bawaan tidak dapat diubah
        $this->post('/assets/categories', ['name' => ''])->assertSessionHasErrors('name');
    }

    public function test_dasbor_navigasi_pencarian_dan_laporan_terdaftar(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $this->newAsset($h->id, $user, $this->fundedBank($h->id, $user), ['name' => 'Proyektor Ruang Tamu']);
        $this->actingAs($user);

        $this->get('/')->assertOk()->assertSee('Aset rumah tangga')->assertSee('Nilai buku')->assertSee('href="'.route('assets.index').'"', false);
        $this->get('/search?q=Proyektor')->assertOk()->assertSee('Proyektor Ruang Tamu');
        $this->get('/search?q=SN-001')->assertOk()->assertSee('Proyektor Ruang Tamu');
        $this->get('/reports')->assertOk()->assertSee('Register aset')->assertSee('Jadwal penyusutan')->assertSee('Nilai aset per kategori');
    }

    public function test_posting_penyusutan_manual_dan_laporan_per_kategori(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $this->newAsset($h->id, $user, $this->fundedBank($h->id, $user), ['acquisition_date' => '2025-01-10']);
        $this->actingAs($user);

        $this->post('/assets/depreciation/run')->assertRedirect();
        $posted = DB::table('depreciation_schedules')->where('household_id', $h->id)->where('status', 'posted')->count();
        $this->assertGreaterThan(0, $posted);
        $this->get('/assets/reports/by-category')->assertOk()->assertSee('Elektronik')->assertSee('Rp 15.000.000');
        app(DepreciationRunner::class)->run($h->id, '2025-12-31');
    }

    public function test_keluaran_html_di_escape(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $this->newAsset($h->id, $user, $this->fundedBank($h->id, $user), ['name' => '<script>alert(1)</script>', 'description' => '<img src=x onerror=alert(2)>']);
        $asset = Asset::query()->firstOrFail();
        $this->actingAs($user);

        $this->get('/assets')->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
        $this->get("/assets/{$asset->id}")->assertOk()->assertDontSee('<img src=x onerror', false);
    }

    public function test_tamu_diarahkan_ke_login(): void
    {
        $this->get('/assets')->assertRedirect('/login');
        $this->post('/assets', [])->assertRedirect('/login');
    }
}
