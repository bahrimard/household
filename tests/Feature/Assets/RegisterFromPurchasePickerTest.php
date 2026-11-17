<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Accounting\Contracts\TransactionReader;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** Alur "Daftarkan sebagai aset" (PRD §14.1): pemilih transaksi pembelian dan tombol di detail transaksi. */
final class RegisterFromPurchasePickerTest extends FeatureTestCase
{
    use AssetFixtures;

    public function test_pemilih_hanya_memuat_pembelian_posted_yang_belum_menjadi_aset_milik_rumah_tangga_ini(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $purchase = $this->postedPurchase($h->id, $user, $bank, '4500000', '1510', '2026-03-10', 'Mesin cuci');
        $expense = $this->postedExpense($h->id, $user, $bank);

        [$other, $hOther] = $this->ownerWithHousehold('Orang Lain');
        $otherBank = $this->fundedBank($hOther->id, $other);
        $this->postedPurchase($hOther->id, $other, $otherBank, '1000000', '1510', '2026-03-11', 'Milik rumah lain');

        $list = app(TransactionReader::class)->unlinkedAssetPurchases($h->id);
        $ids = array_map(fn ($t) => $t->id, $list);

        $this->assertContains($purchase->transactionId, $ids);
        $this->assertNotContains($expense->transactionId, $ids, 'pengeluaran biasa bukan kandidat aset');
        $this->assertCount(1, $list, 'pembelian rumah tangga lain tidak ikut');

        // Setelah didaftarkan sebagai aset, transaksi hilang dari pemilih.
        $this->actingAs($user)->post('/assets/register', ['transaction_id' => $purchase->transactionId, 'category_id' => $this->categoryId()])
            ->assertSessionHasNoErrors();
        $this->assertSame([], app(TransactionReader::class)->unlinkedAssetPurchases($h->id));
    }

    public function test_form_menampilkan_pilihan_transaksi_dan_detail_transaksi_menampilkan_tombol(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $purchase = $this->postedPurchase($h->id, $user, $bank, '4500000', '1510', '2026-03-10', 'Mesin cuci');

        $this->actingAs($user)->get('/assets/create?mode=register')->assertOk()->assertSee('Mesin cuci');
        $this->actingAs($user)->get('/finance/transactions/'.$purchase->transactionId)->assertOk()->assertSee('Daftarkan sebagai aset');

        $this->actingAs($user)->post('/assets/register', ['transaction_id' => $purchase->transactionId, 'category_id' => $this->categoryId()])
            ->assertSessionHasNoErrors();
        $this->actingAs($user)->get('/finance/transactions/'.$purchase->transactionId)->assertOk()->assertDontSee('Daftarkan sebagai aset');
    }

    public function test_pengguna_tanpa_izin_tidak_melihat_pembelian_lewat_form(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $this->postedPurchase($h->id, $user, $bank, '4500000', '1510', '2026-03-10', 'Mesin cuci rahasia');
        $child = World::member($h, $user, 'child');

        $this->actingAs($child)->get('/assets/create?mode=register')->assertForbidden();
    }
}
