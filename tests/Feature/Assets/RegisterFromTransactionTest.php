<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Assets\Application\AssetService;
use App\Modules\Assets\Models\Asset;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;

/** PRD §14.1 Purchase-to-Asset: daftarkan transaksi pembelian yang sudah ada tanpa jurnal ganda. */
final class RegisterFromTransactionTest extends FeatureTestCase
{
    use AssetFixtures;

    public function test_daftarkan_pembelian_sebagai_aset_tanpa_jurnal_ganda(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $purchase = $this->postedPurchase($h->id, $user, $bank);
        $journalsBefore = DB::table('journal_entries')->where('household_id', $h->id)->count();
        $transactionsBefore = DB::table('transactions')->where('household_id', $h->id)->count();

        $asset = app(AssetService::class)->registerFromTransaction($h->id, $user->id, $purchase->transactionId, ['category_id' => $this->categoryId('electronics'), 'name' => 'Mesin Cuci']);

        $this->assertSame($journalsBefore, DB::table('journal_entries')->where('household_id', $h->id)->count(), 'tidak ada jurnal baru');
        $this->assertSame($transactionsBefore, DB::table('transactions')->where('household_id', $h->id)->count());
        $this->assertSame('4500000.0000', $asset->acquisition_cost);
        $this->assertSame('2026-03-10', $asset->acquisition_date->format('Y-m-d'));
        $this->assertSame($this->acc($h->id, '1510'), $asset->asset_account_id);
        $this->assertSame($purchase->transactionId, $asset->acquisition_transaction_id);
        $this->assertSame($purchase->journalEntryId, $asset->acquisition_journal_entry_id);
        $this->assertSame($asset->id, DB::table('transactions')->where('id', $purchase->transactionId)->value('asset_id'));
        $this->assertSame(48, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->count());
    }

    public function test_pembelian_aset_tetap_bukan_beban_dan_tampil_di_neraca(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $purchase = $this->postedPurchase($h->id, $user, $bank);
        app(AssetService::class)->registerFromTransaction($h->id, $user->id, $purchase->transactionId, ['category_id' => $this->categoryId('electronics')]);

        $bs = app(ReportService::class)->balanceSheet($h->id, '2026-03-31');
        $this->assertSame('4500000.0000', collect($bs['assets'])->firstWhere('code', '1510')['own']);
        $this->assertSame('0.0000', app(ReportService::class)->incomeStatement($h->id, '2026-03-01', '2026-03-31')['total_expenses']);
        $this->assertTrue($bs['balanced']);
    }

    public function test_nama_bawaan_dari_deskripsi_transaksi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $purchase = $this->postedPurchase($h->id, $user, $bank, description: 'Kulkas dua pintu');

        $asset = app(AssetService::class)->registerFromTransaction($h->id, $user->id, $purchase->transactionId, ['category_id' => $this->categoryId('furniture')]);

        $this->assertSame('Kulkas dua pintu', $asset->name);
    }

    public function test_pendaftaran_ganda_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $purchase = $this->postedPurchase($h->id, $user, $bank);
        $service = app(AssetService::class);
        $service->registerFromTransaction($h->id, $user->id, $purchase->transactionId, ['category_id' => $this->categoryId()]);

        try {
            $service->registerFromTransaction($h->id, $user->id, $purchase->transactionId, ['category_id' => $this->categoryId()]);
            $this->fail('ganda seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('sudah terdaftar', $e->getMessage());
        }
        $this->assertSame(1, Asset::query()->count());
    }

    public function test_transaksi_pengeluaran_bukan_aset_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $expense = $this->postedExpense($h->id, $user, $bank);

        $this->expectException(DomainRuleViolation::class);
        $this->expectExceptionMessage('Pembelian');
        app(AssetService::class)->registerFromTransaction($h->id, $user->id, $expense->transactionId, ['category_id' => $this->categoryId()]);
    }

    public function test_transaksi_draf_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $draft = app(TransactionService::class)->create($h->id, $user->id, [
            'type' => 'purchase', 'occurred_on' => '2026-03-10', 'description' => 'Draf', 'amount' => '1000000',
            'from_account_id' => $bank, 'to_account_id' => $this->acc($h->id, '1510'),
        ], null)[0];

        $this->expectException(DomainRuleViolation::class);
        $this->expectExceptionMessage('diposting');
        app(AssetService::class)->registerFromTransaction($h->id, $user->id, $draft->id, ['category_id' => $this->categoryId()]);
    }

    public function test_transaksi_rumah_tangga_lain_dan_id_fiktif_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [$other, $h2] = $this->ownerWithHousehold('Pemilik Lain');
        $bank2 = $this->fundedBank($h2->id, $other);
        $foreign = $this->postedPurchase($h2->id, $other, $bank2);
        $service = app(AssetService::class);

        foreach ([$foreign->transactionId, '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa', 'bukan-uuid'] as $id) {
            try {
                $service->registerFromTransaction($h->id, $user->id, $id, ['category_id' => $this->categoryId()]);
                $this->fail("seharusnya ditolak: {$id}");
            } catch (DomainRuleViolation $e) {
                $this->assertStringContainsString('tidak ditemukan', $e->getMessage());
            }
        }
        $this->assertSame(0, Asset::query()->count());
        $this->assertNull(DB::table('transactions')->where('id', $foreign->transactionId)->value('asset_id'));
    }

    public function test_transaksi_perolehan_dari_akuisisi_baru_tidak_dapat_didaftarkan_lagi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);

        $this->expectException(DomainRuleViolation::class);
        app(AssetService::class)->registerFromTransaction($h->id, $user->id, $asset->acquisition_transaction_id, ['category_id' => $this->categoryId()]);
    }

    public function test_kategori_wajib_valid_dan_pemilik_harus_anggota(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $purchase = $this->postedPurchase($h->id, $user, $bank);

        $this->expectException(DomainRuleViolation::class);
        app(AssetService::class)->registerFromTransaction($h->id, $user->id, $purchase->transactionId, ['category_id' => 'tidak-ada']);
    }
}
