<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Assets\Infrastructure\AssetsSearchProvider;
use App\Modules\Assets\Models\Asset;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** Keamanan: IDOR lintas rumah tangga, peran tanpa izin, kepemilikan vs keanggotaan, aset privat, masukan jahat. */
final class AssetSecurityTest extends FeatureTestCase
{
    use AssetFixtures;

    /** @return array{0: User, 1: string, 2: Asset, 3: string, 4: User, 5: string, 6: string} pemilik A, rumah A, aset A, bank A, pemilik B, rumah B, bank B */
    private function twoHouseholds(): array
    {
        [$a, $ha] = $this->ownerWithHousehold('Pemilik A');
        [$b, $hb] = $this->ownerWithHousehold('Pemilik B');
        $bankA = $this->fundedBank($ha->id, $a);
        $bankB = $this->fundedBank($hb->id, $b);
        $asset = $this->newAsset($ha->id, $a, $bankA, ['name' => 'Laptop Rahasia A']);

        return [$a, $ha->id, $asset, $bankA, $b, $hb->id, $bankB];
    }

    private function as(User $user): void
    {
        app('auth')->forgetGuards();
        $this->actingAs($user);
    }

    public function test_idor_web_pengguna_rumah_tangga_lain_tidak_dapat_menyentuh_aset(): void
    {
        [, , $asset, , $b, , $bankB] = $this->twoHouseholds();
        $this->as($b);

        $this->get("/assets/{$asset->id}")->assertNotFound();
        $this->put("/assets/{$asset->id}", ['name' => 'Diretas'])->assertNotFound();
        $this->put("/assets/{$asset->id}/owners", [])->assertNotFound();
        $this->post("/assets/{$asset->id}/revise", ['useful_life_months' => 12])->assertNotFound();
        $this->post("/assets/{$asset->id}/valuations", ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '1'])->assertNotFound();
        $this->post("/assets/{$asset->id}/maintenance", ['performed_on' => '2025-01-01', 'description' => 'x'])->assertNotFound();
        $this->get("/assets/{$asset->id}/price-advisor")->assertNotFound();
        $this->get("/assets/{$asset->id}/dispose")->assertNotFound();
        $this->post("/assets/{$asset->id}/dispose", ['disposed_on' => '2025-01-01', 'proceeds' => '1', 'proceeds_account_id' => $bankB])->assertNotFound();
        $this->get("/assets/{$asset->id}/schedule/export?format=csv")->assertNotFound();

        $this->assertSame('Laptop Rahasia A', Asset::query()->findOrFail($asset->id)->name);
        $this->assertSame('active', Asset::query()->findOrFail($asset->id)->status);
        $this->assertSame(0, DB::table('asset_valuations')->count());
    }

    public function test_idor_api_dan_header_rumah_tangga_palsu(): void
    {
        [, $ha, $asset, , $b, $hb, $bankB] = $this->twoHouseholds();
        Sanctum::actingAs($b);

        foreach (['', '/schedule', '/price-advice'] as $suffix) {
            $this->getJson("/api/v1/assets/{$asset->id}{$suffix}", $this->apiHeaders($hb))->assertNotFound();
        }
        $this->postJson("/api/v1/assets/{$asset->id}/dispose", ['disposed_on' => '2025-01-01', 'proceeds' => '1', 'proceeds_account_id' => $bankB], $this->apiHeaders($hb))->assertNotFound();
        $this->postJson("/api/v1/assets/{$asset->id}/valuations", ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '1'], $this->apiHeaders($hb))->assertNotFound();
        // Menyebut rumah tangga A di header tidak membuat B menjadi anggotanya.
        $this->getJson('/api/v1/assets', $this->apiHeaders($ha))->assertForbidden();
        $this->getJson("/api/v1/assets/{$asset->id}", $this->apiHeaders($ha))->assertForbidden();
        $this->getJson('/api/v1/assets', $this->apiHeaders($hb))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_daftar_laporan_dan_ekspor_tidak_membocorkan_aset_rumah_tangga_lain(): void
    {
        [, , , , $b, $hb] = $this->twoHouseholds();
        $this->newAsset($hb, $b, (string) DB::table('accounts')->where('household_id', $hb)->where('code', '1210')->value('id'), ['name' => 'Laptop B']);
        $this->as($b);

        $this->get('/assets')->assertOk()->assertSee('Laptop B')->assertDontSee('Laptop Rahasia A');
        $this->get('/assets?q=Rahasia')->assertOk()->assertDontSee('Laptop Rahasia A');
        $csv = (string) file_get_contents($this->get('/assets/reports/register?format=csv')->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString('Laptop B', $csv);
        $this->assertStringNotContainsString('Rahasia A', $csv);
        $schedule = (string) file_get_contents($this->get('/assets/reports/schedule?format=csv')->baseResponse->getFile()->getPathname());
        $this->assertStringNotContainsString('Rahasia A', $schedule);
        $this->get('/search?q=Rahasia')->assertOk()->assertDontSee('Laptop Rahasia A');
    }

    public function test_transaksi_dan_akun_rumah_tangga_lain_tidak_dapat_dipakai(): void
    {
        [$a, $ha, , $bankA, $b, $hb, $bankB] = $this->twoHouseholds();
        $foreignPurchase = $this->postedPurchase($hb, $b, $bankB);
        $this->as($a);

        $this->post('/assets/register', ['transaction_id' => $foreignPurchase->transactionId, 'category_id' => $this->categoryId()])->assertSessionHasErrors('transaction_id');
        $this->post('/assets', $this->laptopData($bankB))->assertSessionHasErrors('payment_account_id');
        $other = $this->newAsset($ha, $a, $bankA, ['name' => 'Aset A kedua']);
        $this->post("/assets/{$other->id}/dispose", ['disposed_on' => '2025-01-01', 'proceeds' => '5000000', 'proceeds_account_id' => $bankB])->assertSessionHasErrors('proceeds_account_id');
        $this->assertNull(DB::table('transactions')->where('id', $foreignPurchase->transactionId)->value('asset_id'));
    }

    public function test_peran_tanpa_izin_ditolak_anak_hanya_melihat_eksternal_tidak_punya_akses(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $child = World::member($h, $owner, 'child', 'Anak');
        $external = World::member($h, $owner, 'external', 'Kerabat');
        $member = World::member($h, $owner, 'member', 'Anggota');
        $bank = $this->fundedBank($h->id, $owner);
        $asset = $this->newAsset($h->id, $owner, $bank);
        $payload = $this->laptopData($bank, ['name' => 'Dibuat anak']);

        // Anak: boleh melihat, tidak boleh mengubah, menilai, atau menjual.
        $this->as($child);
        $this->get('/assets')->assertOk()->assertSee('Laptop Kerja');
        $this->get("/assets/{$asset->id}")->assertOk();
        $this->get('/assets/create')->assertForbidden();
        $this->post('/assets', $payload)->assertForbidden();
        $this->put("/assets/{$asset->id}", ['name' => 'x'])->assertForbidden();
        $this->post("/assets/{$asset->id}/valuations", ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '1'])->assertForbidden();
        $this->post("/assets/{$asset->id}/maintenance", ['performed_on' => '2025-01-01', 'description' => 'x'])->assertForbidden();
        $this->post("/assets/{$asset->id}/dispose", ['disposed_on' => '2025-01-01', 'proceeds' => '1', 'proceeds_account_id' => $bank])->assertForbidden();
        $this->post('/assets/depreciation/run')->assertForbidden();

        // Eksternal: tidak punya izin aset sama sekali.
        $this->as($external);
        $this->get('/assets')->assertForbidden();
        $this->get("/assets/{$asset->id}")->assertForbidden();

        // Anggota biasa: boleh mencatat & menilai, tidak boleh menjual/melepas.
        $this->as($member);
        $this->get("/assets/{$asset->id}/dispose")->assertForbidden();
        $this->post("/assets/{$asset->id}/dispose", ['disposed_on' => '2026-01-20', 'proceeds' => '1000000', 'proceeds_account_id' => $bank])->assertForbidden();
        $this->post("/assets/{$asset->id}/valuations", ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '9000000'])->assertRedirect();
        $this->post('/assets', $payload)->assertRedirect();

        $this->assertSame('active', Asset::query()->findOrFail($asset->id)->status);
        $this->assertSame(2, Asset::query()->count());
    }

    public function test_peran_tanpa_izin_ditolak_di_api(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $child = World::member($h, $owner, 'child', 'Anak');
        $external = World::member($h, $owner, 'external', 'Kerabat');
        $bank = $this->fundedBank($h->id, $owner);
        $asset = $this->newAsset($h->id, $owner, $bank);

        Sanctum::actingAs($child);
        $this->getJson('/api/v1/assets', $this->apiHeaders($h->id))->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/assets', $this->laptopData($bank), $this->apiHeaders($h->id))->assertForbidden();
        $this->postJson("/api/v1/assets/{$asset->id}/dispose", ['disposed_on' => '2026-01-20', 'proceeds' => '1', 'proceeds_account_id' => $bank], $this->apiHeaders($h->id))->assertForbidden();
        $this->postJson("/api/v1/assets/{$asset->id}/valuations", ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '1'], $this->apiHeaders($h->id))->assertForbidden();

        app('auth')->forgetGuards();
        Sanctum::actingAs($external);
        $this->getJson('/api/v1/assets', $this->apiHeaders($h->id))->assertForbidden();
        $this->getJson("/api/v1/assets/{$asset->id}", $this->apiHeaders($h->id))->assertForbidden();
    }

    public function test_keanggotaan_tidak_otomatis_memberi_hak_ubah_aset_milik_orang_tertentu(): void
    {
        [$owner, $h] = $this->ownerWithHousehold('Ayah');
        $spouse = World::member($h, $owner, 'member', 'Ibu');
        $teen = World::member($h, $owner, 'member', 'Kakak');
        $admin = World::member($h, $owner, 'admin', 'Wali');
        $bank = $this->fundedBank($h->id, $owner);
        // Laptop milik Ibu 100%.
        $asset = $this->newAsset($h->id, $owner, $bank, ['owners' => [['person_id' => World::personId($spouse), 'percent' => '100']]]);

        // Kakak (anggota, bukan pemilik) dapat melihat tetapi tidak dapat mengubah/menilai/memelihara.
        $this->as($teen);
        $this->get("/assets/{$asset->id}")->assertOk();
        $this->put("/assets/{$asset->id}", ['name' => 'Diganti Kakak'])->assertForbidden();
        $this->post("/assets/{$asset->id}/valuations", ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '1'])->assertForbidden();
        $this->post("/assets/{$asset->id}/maintenance", ['performed_on' => '2025-01-01', 'description' => 'x'])->assertForbidden();
        $this->put("/assets/{$asset->id}/owners", ['owner_percent' => [World::personId($teen) => '100']])->assertForbidden();
        Sanctum::actingAs($teen);
        $this->postJson("/api/v1/assets/{$asset->id}/valuations", ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '1'], $this->apiHeaders($h->id))->assertForbidden();

        // Ibu sebagai pemilik boleh; pengelola (admin) rumah tangga juga boleh.
        $this->as($spouse);
        $this->put("/assets/{$asset->id}", ['name' => 'Laptop Ibu'])->assertRedirect();
        $this->as($admin);
        $this->put("/assets/{$asset->id}", ['name' => 'Laptop Ibu (dicek wali)'])->assertRedirect();

        $this->assertSame('Laptop Ibu (dicek wali)', Asset::query()->findOrFail($asset->id)->name);
        $this->assertSame(0, DB::table('asset_valuations')->count());
    }

    public function test_aset_milik_bersama_tanpa_pemilik_dapat_diubah_anggota_berizin(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $member = World::member($h, $owner, 'member', 'Anggota');
        $asset = $this->newAsset($h->id, $owner, $this->fundedBank($h->id, $owner));

        $this->as($member);
        $this->put("/assets/{$asset->id}", ['location' => 'Ruang tamu'])->assertRedirect();
        $this->assertSame('Ruang tamu', Asset::query()->findOrFail($asset->id)->location);
    }

    public function test_aset_privat_hanya_terlihat_pemilik_bahkan_admin_tidak(): void
    {
        [$owner, $h] = $this->ownerWithHousehold('Ayah');
        $spouse = World::member($h, $owner, 'member', 'Ibu');
        $admin = World::member($h, $owner, 'admin', 'Wali');
        $bank = $this->fundedBank($h->id, $owner);
        $secret = $this->newAsset($h->id, $spouse, $bank, ['name' => 'Perhiasan Pribadi Ibu', 'category_id' => $this->categoryId('jewelry'), 'classification' => 'private', 'owners' => [['person_id' => World::personId($spouse), 'percent' => '100']]]);
        $this->newAsset($h->id, $owner, $bank, ['name' => 'Televisi Bersama']);

        // Admin dan owner rumah tangga (bukan pemilik) tidak melihat apa pun tentang aset privat.
        foreach ([$admin, $owner] as $viewer) {
            $this->as($viewer);
            $this->get("/assets/{$secret->id}")->assertNotFound();
            $this->get("/assets/{$secret->id}/price-advisor")->assertNotFound();
            $this->put("/assets/{$secret->id}", ['name' => 'x'])->assertNotFound();
            $this->post("/assets/{$secret->id}/dispose", ['disposed_on' => '2025-01-01', 'proceeds' => '1', 'proceeds_account_id' => $bank])->assertNotFound();
            $this->get('/assets')->assertOk()->assertSee('Televisi Bersama')->assertDontSee('Perhiasan Pribadi Ibu');
            $csv = (string) file_get_contents($this->get('/assets/reports/register?format=csv')->baseResponse->getFile()->getPathname());
            $this->assertStringNotContainsString('Perhiasan Pribadi', $csv);
            $this->get('/search?q=Perhiasan')->assertOk()->assertDontSee('Perhiasan Pribadi Ibu');
            $this->get('/')->assertOk();
            Sanctum::actingAs($viewer);
            $this->getJson("/api/v1/assets/{$secret->id}", $this->apiHeaders($h->id))->assertNotFound();
            $list = $this->getJson('/api/v1/assets', $this->apiHeaders($h->id))->assertOk();
            $this->assertSame(['Televisi Bersama'], array_column($list->json('data'), 'name'));
        }
        $this->assertSame('Perhiasan Pribadi Ibu', Asset::query()->findOrFail($secret->id)->name);

        // Pemilik aset privat melihat dan mengelolanya; pencarian global hanya untuk pemilik.
        $this->as($spouse);
        $this->get("/assets/{$secret->id}")->assertOk()->assertSee('Perhiasan Pribadi Ibu')->assertSee('Privat');
        $this->get('/assets')->assertOk()->assertSee('Perhiasan Pribadi Ibu');
        $this->assertCount(1, app(AssetsSearchProvider::class)->search($spouse->id, $h->id, 'Perhiasan'));
        $this->assertCount(0, app(AssetsSearchProvider::class)->search($admin->id, $h->id, 'Perhiasan'));
    }

    public function test_masukan_jahat_ditolak_atau_dinetralkan(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        $this->as($user);

        $this->get('/assets/bukan-uuid')->assertNotFound();
        $this->get("/assets/{$asset->id}'; DROP TABLE assets;--")->assertNotFound();
        $this->get("/assets?q=' OR 1=1 --")->assertOk()->assertDontSee('Laptop Kerja');
        $this->get('/assets?q=%25')->assertOk()->assertDontSee('Laptop Kerja');         // wildcard LIKE di-escape
        $this->get('/assets?status=hacked')->assertSessionHasErrors('status');
        $this->get('/assets?category_id=1 OR 1=1')->assertSessionHasErrors('category_id');
        $this->post('/assets', $this->laptopData($bank, ['name' => str_repeat('x', 5000)]))->assertSessionHasErrors('name');
        $this->post('/assets', $this->laptopData($bank, ['acquisition_cost' => '1e308']))->assertSessionHasErrors('acquisition_cost');
        $this->post('/assets', $this->laptopData($bank, ['acquisition_cost' => ['array']]))->assertSessionHasErrors();
        $this->post("/assets/{$asset->id}/valuations", ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '-100'])->assertSessionHasErrors('amount');
        $this->post("/assets/{$asset->id}/valuations", ['valued_on' => '2025-01-01', 'type' => 'market', 'amount' => '1', 'asset_id' => 'x', 'household_id' => 'x'])->assertRedirect();
        $this->put("/assets/{$asset->id}", ['household_id' => '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa', 'status' => 'sold', 'acquisition_cost' => '1'])->assertRedirect();

        $fresh = Asset::query()->findOrFail($asset->id);
        $this->assertSame($h->id, $fresh->household_id, 'mass assignment household_id diabaikan');
        $this->assertSame('active', $fresh->status);
        $this->assertSame('15000000.0000', $fresh->acquisition_cost);
        $this->assertSame(1, Asset::query()->count());
    }
}
