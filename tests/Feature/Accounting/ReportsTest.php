<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Contracts\JournalPoster;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Data\PostJournal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;

final class ReportsTest extends FeatureTestCase
{
    use FinanceFixtures;

    private function reports(): ReportService
    {
        return app(ReportService::class);
    }

    /** Skenario: gaji 10jt, belanja 1,5jt, transfer bank→dompet 2jt, beli laptop 4jt, pinjaman 3jt. */
    private function seedScenario(): array
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $wallet = $this->acc($h->id, '1300');
        $this->income($h->id, $user, $bank, '10000000', '2026-03-01');
        $this->expense($h->id, $user, $bank, '1500000', '2026-03-03');
        $this->postedTx($h->id, $user, ['type' => 'transfer', 'amount' => '2000000', 'occurred_on' => '2026-03-05', 'from_account_id' => $bank, 'to_account_id' => $wallet]);
        $this->postedTx($h->id, $user, ['type' => 'purchase', 'amount' => '4000000', 'occurred_on' => '2026-03-10', 'description' => 'Laptop', 'from_account_id' => $bank, 'to_account_id' => $this->acc($h->id, '1510')]);
        $this->postedTx($h->id, $user, ['type' => 'loan', 'amount' => '3000000', 'occurred_on' => '2026-03-12', 'from_account_id' => $this->acc($h->id, '2200'), 'to_account_id' => $bank]);

        return [$user, $h, $bank, $wallet];
    }

    public function test_neraca_seimbang_dan_hierarkis_dengan_total_di_induk(): void
    {
        [, $h, $bank, $wallet] = $this->seedScenario();

        $bs = $this->reports()->balanceSheet($h->id, '2026-03-31');

        // bank: +10jt -1,5jt -2jt -4jt +3jt = 5,5jt ; dompet 2jt ; laptop 4jt
        $this->assertSame('11500000.0000', $bs['total_assets']);
        $this->assertSame('3000000.0000', $bs['total_liabilities']);
        $this->assertSame('8500000.0000', $bs['net_worth']);
        $this->assertSame('8500000.0000', $bs['current_earnings']);
        $this->assertSame('8500000.0000', $bs['total_equity']);
        $this->assertTrue($bs['balanced']);

        $byCode = collect($bs['assets'])->keyBy('code');
        $this->assertSame('11500000.0000', $byCode['1000']['total']);
        $this->assertSame('5500000.0000', $byCode['1200']['total']); // induk Rekening Bank mencakup BCA
        $this->assertSame('5500000.0000', $byCode['1210']['own']);
        $this->assertSame(0, $byCode['1000']['depth']);
        $this->assertSame(1, $byCode['1200']['depth']);
        $this->assertSame(2, $byCode['1210']['depth']);
        $this->assertArrayNotHasKey('1100', $byCode->all()); // saldo nol disembunyikan
    }

    public function test_laba_rugi_mengabaikan_transfer_pembelian_aset_dan_pinjaman(): void
    {
        [, $h] = $this->seedScenario();

        $is = $this->reports()->incomeStatement($h->id, '2026-03-01', '2026-03-31');

        $this->assertSame('10000000.0000', $is['total_income']);
        $this->assertSame('1500000.0000', $is['total_expenses']);
        $this->assertSame('8500000.0000', $is['net']);
    }

    public function test_arus_kas_mengabaikan_transfer_antar_kas_dan_rekonsiliasi_saldo(): void
    {
        [, $h] = $this->seedScenario();

        $cf = $this->reports()->cashFlow($h->id, '2026-03-01', '2026-03-31');

        $this->assertSame('13000000.0000', $cf['inflow']);   // gaji 10jt + pinjaman 3jt
        $this->assertSame('5500000.0000', $cf['outflow']);   // belanja 1,5jt + laptop 4jt
        $this->assertSame('7500000.0000', $cf['net']);
        $this->assertSame('0.0000', $cf['opening']);
        $this->assertSame('7500000.0000', $cf['closing']);
        $this->assertTrue($cf['reconciles']);
        $this->assertSame(1, $cf['ignored_entries']);        // transfer bank→dompet (net nol)
        $this->assertSame('8500000.0000', $cf['sections']['operating']['total']);  // 10jt - 1,5jt
        $this->assertSame('-4000000.0000', $cf['sections']['investing']['total']); // laptop
        $this->assertSame('3000000.0000', $cf['sections']['financing']['total']);  // pinjaman
    }

    public function test_arus_kas_periode_berikutnya_memakai_saldo_awal_dari_jurnal(): void
    {
        [$user, $h, $bank] = $this->seedScenario();
        $this->income($h->id, $user, $bank, '250000', '2026-04-02');

        $cf = $this->reports()->cashFlow($h->id, '2026-04-01', '2026-04-30');

        $this->assertSame('7500000.0000', $cf['opening']);
        $this->assertSame('250000.0000', $cf['net']);
        $this->assertSame('7750000.0000', $cf['closing']);
    }

    public function test_laporan_dapat_direproduksi_dari_jumlah_jurnal(): void
    {
        [, $h] = $this->seedScenario();

        $tb = $this->reports()->trialBalance($h->id, '2026-03-31');
        $positive = '0';
        foreach (DB::table('journal_lines')->where('household_id', $h->id)->groupBy('account_id')->selectRaw('SUM(debit) - SUM(credit) AS n')->pluck('n') as $n) {
            if (bccomp((string) $n, '0', 4) > 0) {
                $positive = bcadd($positive, (string) $n, 4);
            }
        }

        $this->assertSame($positive, $tb['total_debit']);
        $this->assertSame($positive, $tb['total_credit']);
        $this->assertTrue($tb['balanced']);

        // Saldo tiap akun di neraca saldo == jumlah baris jurnal akun itu.
        foreach ($tb['rows'] as $row) {
            $net = bcadd((string) DB::table('journal_lines')->where('account_id', $row['account_id'])->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) AS n')->value('n'), '0', 4);
            $this->assertSame($net, bcsub($row['debit'], $row['credit'], 4), "akun {$row['code']}");
        }

        // Memanggil laporan dua kali memberi hasil identik (tanpa saldo tersimpan).
        $this->assertSame($this->reports()->balanceSheet($h->id, '2026-03-31'), $this->reports()->balanceSheet($h->id, '2026-03-31'));
    }

    public function test_buku_besar_menelusuri_transaksi_sumber_dengan_saldo_berjalan(): void
    {
        [, $h, $bank] = $this->seedScenario();

        $ledger = $this->reports()->ledger($h->id, $bank, '2026-03-04', '2026-03-31');

        $this->assertSame('8500000.0000', $ledger['opening']);
        $this->assertCount(3, $ledger['rows']);
        $this->assertSame('5500000.0000', $ledger['closing']);
        foreach ($ledger['rows'] as $row) {
            $this->assertDatabaseHas('transactions', ['id' => $row['transaction_id']]);
        }
        $this->assertSame('6500000.0000', $ledger['rows'][0]['balance']); // setelah transfer 2jt
    }

    public function test_buku_besar_akun_grup_mencakup_turunan_dan_menolak_rumah_tangga_lain(): void
    {
        [, $h] = $this->seedScenario();
        [, $other] = $this->ownerWithHousehold('Lain');

        $group = $this->reports()->ledger($h->id, $this->acc($h->id, '1000'), null, null);
        $this->assertNotNull($group);
        $this->assertSame('11500000.0000', $group['closing']);
        $this->assertNull($this->reports()->ledger($h->id, $this->acc($other->id, '1000')));
        $this->assertNull($this->reports()->ledger($h->id, 'bukan-uuid'));
    }

    public function test_dasbor_net_worth_savings_rate_distribusi_dan_saldo_kas(): void
    {
        [, $h] = $this->seedScenario();

        $d = $this->reports()->dashboard($h->id, '2026-03-01', '2026-03-31');

        $this->assertSame('10000000.0000', $d['total_income']);
        $this->assertSame('1500000.0000', $d['total_expenses']);
        $this->assertSame('7500000.0000', $d['net_cash_flow']);
        $this->assertSame('11500000.0000', $d['total_assets']);
        $this->assertSame('3000000.0000', $d['total_liabilities']);
        $this->assertSame('8500000.0000', $d['net_worth']);
        $this->assertSame('8500000.0000', $d['monthly_savings']);
        $this->assertSame('85.00', $d['savings_rate']); // (10jt - 1,5jt) / 10jt
        $this->assertSame('5100', $d['expense_distribution'][0]['code']);
        $this->assertSame('100.00', $d['expense_distribution'][0]['percent']);
        $this->assertSame('4100', $d['income_distribution'][0]['code']);
        $balances = collect($d['cash_balances'])->pluck('balance', 'code');
        $this->assertSame('5500000.0000', $balances['1210']);
        $this->assertSame('2000000.0000', $balances['1300']);
    }

    public function test_dasbor_tanpa_pemasukan_tidak_membagi_dengan_nol_dan_tren_enam_bulan(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->income($h->id, $user, $bank, '1000', '2026-01-15');
        $this->expense($h->id, $user, $bank, '300', '2026-03-10');

        $empty = $this->reports()->dashboard($h->id, '2026-05-01', '2026-05-31');
        $this->assertSame('0.0000', $empty['savings_rate']);

        $trend = $this->reports()->trend($h->id, '2026-03-31', 3);
        $this->assertSame(['2026-01', '2026-02', '2026-03'], array_column($trend, 'month'));
        $this->assertSame('1000.0000', $trend[0]['assets']);
        $this->assertSame('1000.0000', $trend[1]['assets']);
        $this->assertSame('700.0000', $trend[2]['assets']);
        $this->assertSame('-300.0000', $trend[2]['savings']);
    }

    public function test_void_membuat_laporan_kembali_netral_pada_periode_pembalik(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $posted = $this->income($h->id, $user, $bank, '500', '2026-03-05');
        app(TransactionService::class)->void($h->id, $posted->transactionId, $user->id, 'Salah');

        $bs = $this->reports()->balanceSheet($h->id, '2099-12-31');
        $this->assertSame('0.0000', $bs['total_assets']);
        $this->assertTrue($bs['balanced']);
        $is = $this->reports()->incomeStatement($h->id, '2000-01-01', '2099-12-31');
        $this->assertSame('0.0000', $is['net']);
    }

    public function test_akun_kontra_mengurangi_total_aset(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->postedTx($h->id, $user, ['type' => 'purchase', 'amount' => '1000', 'to_account_id' => $this->acc($h->id, '1510'), 'from_account_id' => $this->postedBankFunding($h, $user, $bank)]);
        $contra = app(AccountDirectory::class)->ensureAccount($h->id, '1590', 'Akumulasi Penyusutan', 'asset', '1000', isContra: true);
        $expense = app(AccountDirectory::class)->ensureAccount($h->id, '5830', 'Beban Penyusutan', 'expense', '5000');
        app(JournalPoster::class)->post(new PostJournal(
            $h->id, '2026-03-31', 'Penyusutan', 'adjustment',
            [new JournalLineData($expense->id, '100'), new JournalLineData($contra->id, '0', '100')],
            $user->id,
        ));

        $bs = $this->reports()->balanceSheet($h->id, '2026-03-31');

        $this->assertSame('4900.0000', $bs['total_assets']); // 5000 bank-funding sisa 4000 + laptop 1000 - 100 akumulasi
        $this->assertTrue($bs['balanced']);
        $this->assertSame('-100.0000', collect($bs['assets'])->keyBy('code')['1590']['own']);
    }

    private function postedBankFunding($h, $user, string $bank): string
    {
        $this->income($h->id, $user, $bank, '5000');

        return $bank;
    }
}
