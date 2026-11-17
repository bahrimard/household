<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Application\BudgetService;
use App\Modules\Accounting\Application\PeriodService;
use App\Modules\Accounting\Application\ReconciliationService;
use App\Modules\Accounting\Application\RecurringService;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Models\RecurringTransaction;
use App\Modules\Accounting\Models\Transaction;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;

final class OperationsTest extends FeatureTestCase
{
    use FinanceFixtures;

    // ------------------------------------------------------------ rekonsiliasi

    /** @return array{0: User, 1: Household, 2: string} */
    private function bankWithActivity(): array
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->income($h->id, $user, $bank, '5000000', '2026-03-01');
        $this->expense($h->id, $user, $bank, '1000000', '2026-03-05');
        $this->expense($h->id, $user, $bank, '250000', '2026-03-20');

        return [$user, $h, $bank];
    }

    public function test_rekonsiliasi_selisih_nol_menyelesaikan_dan_membekukan_saldo(): void
    {
        [$user, $h, $bank] = $this->bankWithActivity();
        $svc = app(ReconciliationService::class);
        $rec = $svc->start($h->id, $user->id, $bank, '2026-03-10', '4000000');

        $candidates = $svc->candidates($rec);
        $this->assertCount(2, $candidates); // transaksi 20 Maret melewati tanggal rekening koran
        $this->assertSame('4000000.0000', $svc->summary($rec)['difference'], 'selisih awal = saldo rekening koran');

        foreach ($candidates as $c) {
            $svc->setCleared($h->id, $rec->id, $c['line_id'], true, $user->id);
        }
        $summary = $svc->summary($rec->refresh());
        $this->assertSame('4000000.0000', $summary['cleared_balance']);
        $this->assertSame('0.0000', $summary['difference']);
        $this->assertSame('3750000.0000', $summary['book_balance']);

        $done = $svc->complete($h->id, $rec->id, $user->id);
        $this->assertSame('completed', $done->status);
        $this->assertSame('4000000.0000', bcadd((string) $done->cleared_balance, '0', 4));
        $this->assertSame(2, DB::table('reconciliation_items')->where('reconciliation_id', $rec->id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'finance.reconciliation.completed', 'subject_id' => $rec->id]);
    }

    public function test_rekonsiliasi_dengan_selisih_ditolak_dan_jurnal_tidak_berubah(): void
    {
        [$user, $h, $bank] = $this->bankWithActivity();
        $svc = app(ReconciliationService::class);
        $rec = $svc->start($h->id, $user->id, $bank, '2026-03-31', '3700000');
        $candidates = $svc->candidates($rec);
        $svc->setCleared($h->id, $rec->id, $candidates[0]['line_id'], true, $user->id);

        $summary = $svc->summary($rec);
        $this->assertSame('-1300000.0000', $summary['difference']);
        try {
            $svc->complete($h->id, $rec->id, $user->id);
            $this->fail('selisih seharusnya menolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('Selisih', $e->getMessage());
        }

        // batalkan clear, tandai semua, lalu selisih = 3.700.000 - 3.750.000
        foreach ($candidates as $c) {
            $svc->setCleared($h->id, $rec->id, $c['line_id'], true, $user->id);
        }
        $this->assertSame('-50000.0000', $svc->summary($rec)['difference']);
        $svc->setCleared($h->id, $rec->id, $candidates[2]['line_id'], false, $user->id);
        $this->assertSame('-300000.0000', $svc->summary($rec)['difference']);
        $this->assertSame(3, DB::table('journal_lines')->where('account_id', $bank)->count());
    }

    public function test_rekonsiliasi_berikutnya_memakai_item_yang_sudah_selesai_dan_satu_baris_hanya_sekali(): void
    {
        [$user, $h, $bank] = $this->bankWithActivity();
        $svc = app(ReconciliationService::class);
        $first = $svc->start($h->id, $user->id, $bank, '2026-03-10', '4000000');
        foreach ($svc->candidates($first) as $c) {
            $svc->setCleared($h->id, $first->id, $c['line_id'], true, $user->id);
        }
        $svc->complete($h->id, $first->id, $user->id);

        $second = $svc->start($h->id, $user->id, $bank, '2026-03-31', '3750000');
        $candidates = $svc->candidates($second);
        $this->assertCount(1, $candidates); // hanya sisa yang belum di-clear
        $this->assertSame('-250000.0000', $svc->summary($second)['difference']);
        $svc->setCleared($h->id, $second->id, $candidates[0]['line_id'], true, $user->id);
        $this->assertSame('0.0000', $svc->summary($second)['difference']);

        $this->expectException(DomainRuleViolation::class); // baris yang sudah selesai tidak dapat di-clear ulang
        $lineOfFirst = (string) DB::table('reconciliation_items')->where('reconciliation_id', $first->id)->value('journal_line_id');
        $svc->setCleared($h->id, $second->id, $lineOfFirst, true, $user->id);
    }

    public function test_rekonsiliasi_hanya_untuk_akun_kas_satu_terbuka_dan_batas_rumah_tangga(): void
    {
        [$user, $h, $bank] = $this->bankWithActivity();
        [$other, $hOther] = $this->ownerWithHousehold('Lain');
        $svc = app(ReconciliationService::class);

        try {
            $svc->start($h->id, $user->id, $this->acc($h->id, '1510'), '2026-03-31', '0');
            $this->fail('akun non-kas');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }
        $rec = $svc->start($h->id, $user->id, $bank, '2026-03-31', '0');
        try {
            $svc->start($h->id, $user->id, $bank, '2026-03-31', '0');
            $this->fail('ganda');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }
        $this->assertNull($svc->find($hOther->id, $rec->id));
        try {
            $svc->setCleared($hOther->id, $rec->id, (string) DB::table('journal_lines')->where('account_id', $bank)->value('id'), true, $other->id);
            $this->fail('rumah tangga lain');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }
        $svc->cancel($h->id, $rec->id, $user->id);
        $this->assertNull($svc->find($h->id, $rec->id));
    }

    // ------------------------------------------------------------ transaksi berulang

    private function recurring(string $householdId, $user, string $bank, array $override = []): RecurringTransaction
    {
        return app(RecurringService::class)->create($householdId, $user->id, $override + [
            'name' => 'Listrik bulanan', 'type' => 'expense', 'amount' => '350000', 'description' => 'Tagihan listrik',
            'from_account_id' => $bank, 'category_account_id' => $this->acc($householdId, '5300'),
            'frequency' => 'monthly', 'interval_n' => 1, 'start_date' => '2026-01-31', 'auto_post' => false,
        ]);
    }

    public function test_transaksi_berulang_membuat_draf_per_kemunculan_dan_idempoten(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $recurring = $this->recurring($h->id, $user, $bank);

        $stats = app(RecurringService::class)->runDue('2026-03-31');
        $this->assertSame(['created' => 3, 'posted' => 0, 'failed' => 0], $stats);
        $dates = Transaction::query()->where('recurring_id', $recurring->id)->orderBy('occurred_on')->pluck('occurred_on')->map(fn ($d) => $d->format('Y-m-d'))->all();
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], $dates);
        $this->assertSame('draft', Transaction::query()->where('recurring_id', $recurring->id)->value('status'));

        $again = app(RecurringService::class)->runDue('2026-03-31');
        $this->assertSame(0, $again['created']);
        $this->assertSame(3, Transaction::query()->where('recurring_id', $recurring->id)->count());
        $this->assertSame('2026-04-30', RecurringTransaction::query()->findOrFail($recurring->id)->next_run_on->format('Y-m-d'));
    }

    public function test_transaksi_berulang_posting_otomatis_berakhir_pada_tanggal_akhir(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $recurring = $this->recurring($h->id, $user, $bank, ['auto_post' => true, 'start_date' => '2026-03-01', 'end_date' => '2026-03-20', 'frequency' => 'weekly']);

        $stats = app(RecurringService::class)->runDue('2026-06-01');

        $this->assertSame(['created' => 3, 'posted' => 3, 'failed' => 0], $stats); // 1, 8, 15 Maret
        $this->assertSame('-1050000.0000', $this->net($bank));
        $fresh = RecurringTransaction::query()->findOrFail($recurring->id);
        $this->assertFalse($fresh->is_active);
        $this->assertNull($fresh->next_run_on);
        $this->assertSame(3, $fresh->runs_count);
    }

    public function test_posting_otomatis_ke_periode_terkunci_tetap_draf_dan_dicatat(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $period = app(PeriodService::class)->create($h->id, $user->id, 'Maret', '2026-03-01', '2026-03-31');
        app(PeriodService::class)->lock($h->id, $period->id, $user->id);
        $this->recurring($h->id, $user, $bank, ['auto_post' => true, 'start_date' => '2026-03-10']);

        $stats = app(RecurringService::class)->runDue('2026-03-15');

        $this->assertSame(['created' => 1, 'posted' => 0, 'failed' => 1], $stats);
        $this->assertSame('draft', Transaction::query()->where('household_id', $h->id)->value('status'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'finance.recurring.post_failed']);
    }

    public function test_transaksi_berulang_dijeda_dan_validasi_konfigurasi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $svc = app(RecurringService::class);
        $recurring = $this->recurring($h->id, $user, $bank);
        $svc->setActive($h->id, $recurring->id, $user->id, false);
        $this->assertSame(['created' => 0, 'posted' => 0, 'failed' => 0], $svc->runDue('2026-12-31'));

        foreach ([
            ['frequency' => 'hourly'], ['interval_n' => 0], ['type' => 'purchase'], ['amount' => '0'],
            ['start_date' => '2026-02-30'], ['end_date' => '2025-01-01'], ['name' => ''],
            ['category_account_id' => $this->acc($h->id, '4100')], // kategori pendapatan untuk pengeluaran
        ] as $bad) {
            try {
                $this->recurring($h->id, $user, $bank, $bad);
                $this->fail('konfigurasi buruk seharusnya ditolak: '.json_encode($bad));
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $svc->delete($h->id, $recurring->id, $user->id);
        $this->assertNull(RecurringTransaction::query()->find($recurring->id));
    }

    public function test_perintah_artisan_dan_jadwal_harian_terdaftar(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->recurring($h->id, $user, $bank, ['start_date' => '2026-03-01']);

        $this->artisan('accounting:run-recurring', ['--date' => '2026-03-02'])->expectsOutputToContain('Dibuat: 1')->assertSuccessful();

        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'accounting:run-recurring'));
        $this->assertCount(1, $events);
        $this->assertSame('30 1 * * *', $events->first()->expression);
    }

    // ------------------------------------------------------------ anggaran

    public function test_anggaran_vs_realisasi_dari_jurnal_dengan_rollup_induk(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $budgets = app(BudgetService::class);
        $this->expense($h->id, $user, $bank, '800000', '2026-03-05', '5100');
        $this->expense($h->id, $user, $bank, '300000', '2026-03-09', '5200');
        $this->expense($h->id, $user, $bank, '999', '2026-04-01', '5100'); // bulan lain

        $budgets->set($h->id, $user->id, $this->acc($h->id, '5100'), 'monthly', '2026-03-17', '1000000');
        $budgets->set($h->id, $user->id, $this->acc($h->id, '5200'), 'monthly', '2026-03-01', '200000');
        $budgets->set($h->id, $user->id, $this->acc($h->id, '5000'), 'monthly', '2026-03-01', '2000000'); // akun grup

        $report = $budgets->report($h->id, 'monthly', '2026-03-20');
        $rows = collect($report['rows'])->keyBy('code');

        $this->assertSame(['2026-03-01', '2026-03-31'], [$report['from'], $report['to']]);
        $this->assertSame('800000.0000', $rows['5100']['actual']);
        $this->assertSame('200000.0000', $rows['5100']['remaining']);
        $this->assertSame('80.00', $rows['5100']['percent']);
        $this->assertSame('warning', $rows['5100']['status']);
        $this->assertSame('over', $rows['5200']['status']);
        $this->assertSame('-100000.0000', $rows['5200']['remaining']);
        $this->assertSame('1100000.0000', $rows['5000']['actual']); // 5100 + 5200
        $this->assertSame('ok', $rows['5000']['status']);

        // upsert: set ulang memperbarui, bukan menggandakan
        $budgets->set($h->id, $user->id, $this->acc($h->id, '5100'), 'monthly', '2026-03-01', '1500000');
        $this->assertSame(3, DB::table('budgets')->where('household_id', $h->id)->count());
        $this->assertSame('1500000.0000', collect($budgets->report($h->id, 'monthly', '2026-03-01')['rows'])->keyBy('code')['5100']['budget']);
        $this->assertSame([], $budgets->report($h->id, 'monthly', '2026-05-01')['rows']);
    }

    public function test_anggaran_tahunan_dan_validasi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [, $other] = $this->ownerWithHousehold('Lain');
        $budgets = app(BudgetService::class);
        $this->expense($h->id, $user, $this->bank($h->id, $user), '100', '2026-02-01', '5100');

        $budgets->set($h->id, $user->id, $this->acc($h->id, '5100'), 'yearly', '2026-08-08', '1200');
        $this->assertSame('2026-01-01', $budgets->report($h->id, 'yearly', '2026-06-01')['from']);
        $this->assertSame('100.0000', $budgets->report($h->id, 'yearly', '2026-06-01')['rows'][0]['actual']);

        foreach ([
            ['5100', 'weekly', '2026-01-01', '10'], ['1100', 'monthly', '2026-01-01', '10'], ['5100', 'monthly', 'bukan', '10'], ['5100', 'monthly', '2026-01-01', '-5'],
        ] as [$code, $type, $date, $amount]) {
            try {
                $budgets->set($h->id, $user->id, $this->acc($h->id, $code), $type, $date, $amount);
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(DomainRuleViolation::class);
        $budgets->set($h->id, $user->id, $this->acc($other->id, '5100'), 'monthly', '2026-01-01', '10');
    }

    public function test_void_dicatat_di_periode_berjalan_sehingga_realisasi_periode_lama_tetap(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $posted = $this->expense($h->id, $user, $bank, '400', '2026-03-05', '5100');
        app(BudgetService::class)->set($h->id, $user->id, $this->acc($h->id, '5100'), 'monthly', '2026-03-01', '1000');
        app(TransactionService::class)->void($h->id, $posted->transactionId, $user->id, 'Batal');

        // pembalik dicatat pada hari ini (periode berjalan), bukan Maret: realisasi Maret tetap memuat transaksi aslinya
        $row = app(BudgetService::class)->report($h->id, 'monthly', '2026-03-01')['rows'][0];
        $this->assertSame('400.0000', $row['actual']);
    }
}
