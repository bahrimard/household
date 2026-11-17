<?php

declare(strict_types=1);

namespace Tests\Feature\Assets;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Assets\Application\DepreciationRunner;
use App\Modules\Assets\Application\DisposalService;
use App\Modules\Assets\Models\Asset;
use App\Modules\Identity\Models\User;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Assets\Concerns\AssetFixtures;
use Tests\FeatureTestCase;

final class DisposalTest extends FeatureTestCase
{
    use AssetFixtures;

    /** @return array{0: User, 1: string, 2: string, 3: Asset} user, household id, bank, laptop yang sudah disusutkan 24 bulan */
    private function laptopAfterTwoYears(): array
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        app(DepreciationRunner::class)->run($h->id, '2025-12-31');

        return [$user, $h->id, $bank, $asset];
    }

    /** @return array<string, array{debit: string, credit: string}> baris jurnal per kode akun */
    private function journalByCode(string $entryId): array
    {
        $rows = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.journal_entry_id', $entryId)->orderBy('l.line_no')->get(['a.code', 'l.debit', 'l.credit']);
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->code] = ['debit' => bcadd((string) $r->debit, '0', 4), 'credit' => bcadd((string) $r->credit, '0', 4)];
        }

        return $out;
    }

    public function test_penjualan_dengan_laba_menghasilkan_jurnal_dan_saldo_yang_benar(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();

        $disposal = app(DisposalService::class)->dispose($h, $user->id, $asset->id, [
            'disposed_on' => '2026-01-20', 'proceeds' => '11000000', 'proceeds_account_id' => $bank, 'counterparty' => 'Pak Andi',
        ]);

        $this->assertSame('9600000.0000', $disposal->book_value_at_disposal);
        $this->assertSame('5400000.0000', $disposal->accumulated_at_disposal);
        $this->assertSame('1400000.0000', $disposal->gain_loss);
        $this->assertSame('sold', $disposal->disposal_type);

        $journal = $this->journalByCode((string) $disposal->journal_entry_id);
        $this->assertSame(['1210', '1590', '1510', '4910'], array_map(strval(...), array_keys($journal)));
        $this->assertSame('11000000.0000', $journal['1210']['debit']);
        $this->assertSame('5400000.0000', $journal['1590']['debit']);
        $this->assertSame('15000000.0000', $journal['1510']['credit']);
        $this->assertSame('1400000.0000', $journal['4910']['credit']);

        $this->assertSame('asset_disposal', DB::table('transactions')->where('id', $disposal->transaction_id)->value('type'));
        $this->assertSame('sold', Asset::query()->findOrFail($asset->id)->status);
        // Saldo akun: aset & akumulasi nol; laba 1,4jt; bank 85jt + 11jt.
        $this->assertSame('0.0000', $this->net($this->acc($h, '1510')));
        $this->assertSame('0.0000', $this->net($this->acc($h, '1590')));
        $this->assertSame('-1400000.0000', $this->net($this->acc($h, '4910')));
        $this->assertSame('96000000.0000', $this->net($bank));
        $this->assertSame('5400000.0000', $this->net($this->acc($h, '5830')));
    }

    public function test_penjualan_dengan_rugi(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();

        $disposal = app(DisposalService::class)->dispose($h, $user->id, $asset->id, ['disposed_on' => '2026-01-20', 'proceeds' => '8000000', 'proceeds_account_id' => $bank]);

        $this->assertSame('-1600000.0000', $disposal->gain_loss);
        $journal = $this->journalByCode((string) $disposal->journal_entry_id);
        $this->assertSame('1600000.0000', $journal['5840']['debit']);
        $this->assertArrayNotHasKey('4910', $journal);
        $this->assertSame('1600000.0000', $this->net($this->acc($h, '5840')));
    }

    public function test_penjualan_impas_tanpa_baris_laba_rugi(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();

        $disposal = app(DisposalService::class)->dispose($h, $user->id, $asset->id, ['disposed_on' => '2026-01-20', 'proceeds' => '9600000', 'proceeds_account_id' => $bank]);

        $this->assertSame('0.0000', $disposal->gain_loss);
        $journal = $this->journalByCode((string) $disposal->journal_entry_id);
        $this->assertSame(['1210', '1590', '1510'], array_map(strval(...), array_keys($journal)));
        $this->assertSame('0.0000', $this->net($this->acc($h, '4910')));
        $this->assertSame('0.0000', $this->net($this->acc($h, '5840')));
    }

    public function test_biaya_penjualan_mengurangi_kas_dan_laba(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();

        $disposal = app(DisposalService::class)->dispose($h, $user->id, $asset->id, ['disposed_on' => '2026-01-20', 'proceeds' => '10000000', 'selling_costs' => '500000', 'proceeds_account_id' => $bank]);

        $this->assertSame('-100000.0000', $disposal->gain_loss);       // 9,5jt bersih - 9,6jt nilai buku
        $this->assertSame('85000000.0000', bcadd($this->net($bank), '-9500000', 4));
    }

    public function test_catch_up_penyusutan_diposting_sampai_tanggal_pelepasan(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        // Tidak ada run sebelumnya: pelepasan 2024-06-10 harus memposting Jan-Mei 2024 (5 x 225.000) lebih dulu.

        $disposal = app(DisposalService::class)->dispose($h->id, $user->id, $asset->id, ['disposed_on' => '2024-06-10', 'proceeds' => '14000000', 'proceeds_account_id' => $bank]);

        $this->assertSame('1125000.0000', $disposal->accumulated_at_disposal);
        $this->assertSame('13875000.0000', $disposal->book_value_at_disposal);
        $this->assertSame('125000.0000', $disposal->gain_loss);
        $this->assertSame(5, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->where('status', 'posted')->count());
    }

    public function test_sisa_jadwal_ditandai_skipped_dan_penyusutan_berhenti(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();
        app(DisposalService::class)->dispose($h, $user->id, $asset->id, ['disposed_on' => '2026-01-20', 'proceeds' => '9000000', 'proceeds_account_id' => $bank]);

        $rows = DB::table('depreciation_schedules')->where('asset_id', $asset->id)->get();
        $this->assertSame(24, $rows->where('status', 'posted')->count());
        $this->assertSame(36, $rows->where('status', 'skipped')->count());
        $this->assertSame(0, $rows->where('status', 'scheduled')->count());
        $this->assertStringContainsString('dilepas', (string) $rows->firstWhere('status', 'skipped')->skip_reason);

        $adjustments = DB::table('transactions')->where('household_id', $h)->where('type', 'adjustment')->count();
        $report = app(DepreciationRunner::class)->run($h, '2035-12-31');
        $this->assertSame(0, $report['posted']);
        $this->assertSame($adjustments, DB::table('transactions')->where('household_id', $h)->where('type', 'adjustment')->count());
    }

    public function test_pelepasan_ganda_ditolak(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();
        $service = app(DisposalService::class);
        $service->dispose($h, $user->id, $asset->id, ['disposed_on' => '2026-01-20', 'proceeds' => '9000000', 'proceeds_account_id' => $bank]);

        try {
            $service->dispose($h, $user->id, $asset->id, ['disposed_on' => '2026-01-21', 'proceeds' => '9000000', 'proceeds_account_id' => $bank]);
            $this->fail('pelepasan ganda seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('sudah dilepas', $e->getMessage());
        }
        $this->assertSame(1, DB::table('asset_disposals')->where('asset_id', $asset->id)->count());
        $this->assertSame(1, DB::table('transactions')->where('household_id', $h)->where('type', 'asset_disposal')->count());
        $this->assertSame('94000000.0000', $this->net($bank));
    }

    public function test_dihapuskan_tanpa_hasil_seluruh_nilai_buku_menjadi_rugi(): void
    {
        [$user, $h, , $asset] = $this->laptopAfterTwoYears();

        $disposal = app(DisposalService::class)->dispose($h, $user->id, $asset->id, ['disposed_on' => '2026-01-20', 'disposal_type' => 'written_off']);

        $this->assertSame('written_off', Asset::query()->findOrFail($asset->id)->status);
        $this->assertSame('-9600000.0000', $disposal->gain_loss);
        $this->assertSame('9600000.0000', $this->net($this->acc($h, '5840')));
        $this->assertNull($disposal->proceeds_account_id);
    }

    public function test_aturan_masukan_pelepasan(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();
        $service = app(DisposalService::class);
        $base = ['disposed_on' => '2026-01-20', 'proceeds' => '9000000', 'proceeds_account_id' => $bank];

        $cases = [
            'akun penerimaan wajib' => ['proceeds_account_id' => null],
            'akun penerimaan beban' => ['proceeds_account_id' => $this->acc($h, '5100')],
            'akun penerimaan = akun aset' => ['proceeds_account_id' => $this->acc($h, '1510')],
            'akun penerimaan kontra' => ['proceeds_account_id' => $this->acc($h, '1590')],
            'masa depan' => ['disposed_on' => now()->addDays(2)->format('Y-m-d')],
            'sebelum perolehan' => ['disposed_on' => '2023-12-31'],
            'sebelum penyusutan terakhir diposting' => ['disposed_on' => '2025-06-30'],
            'tanggal buruk' => ['disposed_on' => '2026-02-31'],
            'biaya melebihi harga' => ['selling_costs' => '9000001'],
            'harga negatif' => ['proceeds' => '-5'],
            'jenis tak dikenal' => ['disposal_type' => 'dibuang'],
            'dijual tanpa harga' => ['proceeds' => '0', 'disposal_type' => 'sold'],
        ];
        foreach ($cases as $label => $override) {
            try {
                $service->dispose($h, $user->id, $asset->id, $override + $base);
                $this->fail("seharusnya ditolak: {$label}");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('active', Asset::query()->findOrFail($asset->id)->status);
        $this->assertSame(0, DB::table('asset_disposals')->count());
    }

    public function test_periode_terkunci_pada_tanggal_pelepasan_menggagalkan_seluruhnya(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();
        $this->lockMonth($h, $user, '2026-01-01', '2026-01-31');

        try {
            app(DisposalService::class)->dispose($h, $user->id, $asset->id, ['disposed_on' => '2026-01-20', 'proceeds' => '9000000', 'proceeds_account_id' => $bank]);
            $this->fail('seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('terkunci', $e->getMessage());
        }
        $this->assertSame('active', Asset::query()->findOrFail($asset->id)->status);
        $this->assertSame(0, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->where('status', 'skipped')->count());
    }

    public function test_catch_up_yang_terblokir_periode_terkunci_membatalkan_penyusutan_yang_sempat_diposting(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $asset = $this->newAsset($h->id, $user, $bank);
        $this->lockMonth($h->id, $user, '2024-03-01', '2024-03-31');   // periode 3 terkunci, periode 1-2 belum diposting

        try {
            app(DisposalService::class)->dispose($h->id, $user->id, $asset->id, ['disposed_on' => '2024-05-10', 'proceeds' => '14000000', 'proceeds_account_id' => $bank]);
            $this->fail('seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('belum dapat diposting', $e->getMessage());
        }
        $this->assertSame(0, DB::table('depreciation_schedules')->where('asset_id', $asset->id)->where('status', 'posted')->count());
        $this->assertSame(0, DB::table('transactions')->where('household_id', $h->id)->where('type', 'adjustment')->count());
    }

    public function test_pelepasan_tanah_tanpa_penyusutan_membukukan_laba(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->fundedBank($h->id, $user);
        $land = $this->newAsset($h->id, $user, $bank, ['name' => 'Tanah', 'category_id' => $this->categoryId('land'), 'acquisition_cost' => '80000000', 'salvage_value' => null, 'useful_life_months' => null]);

        $disposal = app(DisposalService::class)->dispose($h->id, $user->id, $land->id, ['disposed_on' => '2025-05-05', 'proceeds' => '95000000', 'proceeds_account_id' => $bank]);

        $this->assertSame('15000000.0000', $disposal->gain_loss);
        $this->assertSame(['1210', '1530', '4910'], array_map(strval(...), array_keys($this->journalByCode((string) $disposal->journal_entry_id))));
    }

    public function test_pratinjau_tidak_menulis_apa_pun_dan_sama_dengan_hasil_akhir(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();
        $service = app(DisposalService::class);
        $input = ['disposed_on' => '2026-01-20', 'proceeds' => '11000000', 'proceeds_account_id' => $bank];
        $journalsBefore = DB::table('journal_entries')->count();

        $preview = $service->preview($asset, $input);

        $this->assertSame($journalsBefore, DB::table('journal_entries')->count());
        $this->assertSame('active', Asset::query()->findOrFail($asset->id)->status);
        $this->assertSame('1400000.0000', $preview['gain_loss']);
        $this->assertSame(['1210', '1590', '1510', '4910'], array_column($preview['journal'], 'code'));

        $disposal = $service->dispose($h, $user->id, $asset->id, $input);
        $this->assertSame($preview['gain_loss'], $disposal->gain_loss);
    }

    public function test_neraca_setelah_pelepasan_konsisten(): void
    {
        [$user, $h, $bank, $asset] = $this->laptopAfterTwoYears();
        app(DisposalService::class)->dispose($h, $user->id, $asset->id, ['disposed_on' => '2026-01-20', 'proceeds' => '11000000', 'proceeds_account_id' => $bank]);

        $bs = app(ReportService::class)->balanceSheet($h, '2026-01-31');

        $this->assertSame('96000000.0000', $bs['total_assets']);
        $this->assertTrue($bs['balanced']);
        $this->assertSame('96000000.0000', $bs['net_worth']);
    }

    public function test_pelepasan_aset_rumah_tangga_lain_ditolak(): void
    {
        [$user, $h, , $asset] = $this->laptopAfterTwoYears();
        [$other, $h2] = $this->ownerWithHousehold('Pemilik Lain');
        $bank2 = $this->fundedBank($h2->id, $other);

        $this->expectException(DomainRuleViolation::class);
        app(DisposalService::class)->dispose($h2->id, $other->id, $asset->id, ['disposed_on' => '2026-01-20', 'proceeds' => '9000000', 'proceeds_account_id' => $bank2]);
        unset($user, $h);
    }
}
