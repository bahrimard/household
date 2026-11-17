<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Application\PeriodService;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Contracts\ActivityExpenseReader;
use App\Modules\Accounting\Contracts\JournalPoster;
use App\Modules\Accounting\Contracts\TransactionReader;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Data\PostJournal;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\Transaction;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class LedgerIntegrityTest extends FeatureTestCase
{
    use FinanceFixtures;

    public function test_posting_income_menghasilkan_jurnal_berimbang_dan_transaksi_posted(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);

        $posted = $this->income($h->id, $user, $bank, '5000000');

        $tx = Transaction::query()->findOrFail($posted->transactionId);
        $this->assertSame('posted', $tx->status);
        $lines = DB::table('journal_lines')->where('journal_entry_id', $posted->journalEntryId)->get();
        $this->assertCount(2, $lines);
        $this->assertSame('5000000.0000', $this->net($bank));
        $this->assertSame('-5000000.0000', $this->net($this->acc($h->id, '4100')));
        $this->assertEqualsWithDelta(0.0, (float) $lines->sum('debit') - (float) $lines->sum('credit'), 0.00001);
    }

    public function test_trigger_database_menolak_jurnal_tidak_seimbang(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $tx = $this->draftTx($h->id, $user, ['type' => 'income', 'amount' => '10', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')]);

        $entryId = (string) Str::uuid7();
        DB::table('journal_entries')->insert([
            'id' => $entryId, 'household_id' => $h->id, 'transaction_id' => $tx->id, 'entry_date' => '2026-03-05',
            'description' => 'Tidak seimbang', 'currency' => 'IDR', 'posted_by' => $user->id, 'created_at' => now(),
        ]);
        foreach ([['debit' => '100', 'credit' => '0', 'account' => $bank], ['debit' => '0', 'credit' => '99', 'account' => $this->acc($h->id, '4100')]] as $i => $l) {
            DB::table('journal_lines')->insert([
                'id' => (string) Str::uuid7(), 'journal_entry_id' => $entryId, 'household_id' => $h->id, 'account_id' => $l['account'],
                'entry_date' => '2026-03-05', 'debit' => $l['debit'], 'credit' => $l['credit'], 'line_no' => $i + 1, 'created_at' => now(),
            ]);
        }

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('tidak seimbang');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_trigger_database_menolak_entri_dengan_kurang_dari_dua_baris(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $tx = $this->draftTx($h->id, $user, ['type' => 'income', 'amount' => '10', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')]);
        DB::table('journal_entries')->insert([
            'id' => (string) Str::uuid7(), 'household_id' => $h->id, 'transaction_id' => $tx->id, 'entry_date' => '2026-03-05',
            'description' => 'Kosong', 'currency' => 'IDR', 'posted_by' => $user->id, 'created_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_constraint_baris_jurnal_menolak_debit_dan_kredit_bersamaan_atau_negatif(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $posted = $this->income($h->id, $user, $this->bank($h->id, $user), '10');

        foreach ([['debit' => '5', 'credit' => '5'], ['debit' => '0', 'credit' => '0'], ['debit' => '-5', 'credit' => '0']] as $amounts) {
            try {
                DB::transaction(fn () => DB::table('journal_lines')->insert([
                    'id' => (string) Str::uuid7(), 'journal_entry_id' => $posted->journalEntryId, 'household_id' => $h->id,
                    'account_id' => $this->acc($h->id, '1100'), 'entry_date' => '2026-03-05', 'line_no' => 9, 'created_at' => now(),
                ] + $amounts));
                $this->fail('seharusnya ditolak CHECK');
            } catch (QueryException $e) {
                $this->assertStringContainsString('journal_lines_amounts_chk', $e->getMessage());
            }
        }
    }

    public function test_jurnal_tidak_dapat_diubah_atau_dihapus(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $posted = $this->income($h->id, $user, $this->bank($h->id, $user), '10');

        $attempts = [
            fn () => DB::table('journal_entries')->where('id', $posted->journalEntryId)->update(['description' => 'diubah']),
            fn () => DB::table('journal_entries')->where('id', $posted->journalEntryId)->delete(),
            fn () => DB::table('journal_lines')->where('journal_entry_id', $posted->journalEntryId)->update(['debit' => '999']),
            fn () => DB::table('journal_lines')->where('journal_entry_id', $posted->journalEntryId)->delete(),
            fn () => JournalEntry::query()->findOrFail($posted->journalEntryId)->forceFill(['description' => 'x'])->save(),
        ];
        foreach ($attempts as $i => $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail("percobaan {$i} seharusnya ditolak");
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        $this->assertSame(2, DB::table('journal_lines')->where('journal_entry_id', $posted->journalEntryId)->count());
    }

    public function test_transaksi_posted_tidak_dapat_diedit_lewat_service_maupun_database(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $posted = $this->income($h->id, $user, $this->bank($h->id, $user), '10');
        $svc = app(TransactionService::class);

        try {
            $svc->update($h->id, $posted->transactionId, $user->id, ['type' => 'income', 'amount' => '999', 'occurred_on' => '2026-03-05', 'description' => 'x']);
            $this->fail('service seharusnya menolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('draf', $e->getMessage());
        }

        foreach ([['amount' => '999'], ['description' => 'diubah'], ['occurred_on' => '2026-04-01'], ['status' => 'draft'], ['to_account_id' => null]] as $change) {
            try {
                DB::transaction(fn () => DB::table('transactions')->where('id', $posted->transactionId)->update($change));
                $this->fail('trigger seharusnya menolak '.json_encode($change));
            } catch (QueryException $e) {
                $this->assertStringContainsString('sudah diposting', $e->getMessage());
            }
        }
        try {
            DB::transaction(fn () => DB::table('transactions')->where('id', $posted->transactionId)->delete());
            $this->fail('hapus seharusnya ditolak');
        } catch (QueryException $e) {
            $this->assertStringContainsString('tidak boleh dihapus', $e->getMessage());
        }
        $this->assertSame('10.0000', (string) DB::table('transactions')->where('id', $posted->transactionId)->value('amount'));
    }

    public function test_void_membuat_jurnal_pembalik_dan_saldo_kembali_nol(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $posted = $this->income($h->id, $user, $bank, '750000');

        $reversalId = app(TransactionService::class)->void($h->id, $posted->transactionId, $user->id, 'Salah catat');

        $tx = Transaction::query()->findOrFail($posted->transactionId);
        $this->assertSame('voided', $tx->status);
        $this->assertSame($reversalId, $tx->reversal_journal_entry_id);
        $this->assertSame('Salah catat', $tx->void_reason);
        $this->assertSame($posted->journalEntryId, JournalEntry::query()->findOrFail($reversalId)->reversal_of_id);
        $this->assertSame(2, JournalEntry::query()->where('transaction_id', $tx->id)->count());
        $this->assertSame('0.0000', $this->net($bank));
        $this->assertSame('0.0000', $this->net($this->acc($h->id, '4100')));
        // jurnal asli tetap utuh
        $this->assertSame('750000.0000', bcadd((string) DB::table('journal_lines')->where('journal_entry_id', $posted->journalEntryId)->sum('debit'), '0', 4));
        $this->assertDatabaseHas('audit_logs', ['action' => 'finance.transaction.voided', 'subject_id' => $tx->id]);
    }

    public function test_void_dua_kali_atau_void_draf_ditolak_dan_alasan_wajib(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $posted = $this->income($h->id, $user, $bank, '10');
        $svc = app(TransactionService::class);

        try {
            $svc->void($h->id, $posted->transactionId, $user->id, '   ');
            $this->fail('alasan kosong seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertSame('reason', $e->field);
        }

        $svc->void($h->id, $posted->transactionId, $user->id, 'Batal');
        try {
            $svc->void($h->id, $posted->transactionId, $user->id, 'Batal lagi');
            $this->fail('void kedua seharusnya ditolak');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }

        $draft = $this->draftTx($h->id, $user, ['type' => 'income', 'amount' => '5', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')]);
        $this->expectException(DomainRuleViolation::class);
        $svc->void($h->id, $draft->id, $user->id, 'Draf');
    }

    public function test_jurnal_pembalik_tidak_dapat_dibalik_dan_void_lewat_kontrak_poster(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $posted = $this->income($h->id, $user, $this->bank($h->id, $user), '10');
        $poster = app(JournalPoster::class);

        $reversalId = $poster->reverse($h->id, $posted->journalEntryId, 'Koreksi', $user->id);

        $this->expectException(DomainRuleViolation::class);
        $poster->reverse($h->id, $reversalId, 'Balik lagi', $user->id);
    }

    public function test_idempotensi_post_journal_dengan_key_sama_menghasilkan_satu_transaksi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $command = new PostJournal($h->id, '2026-03-05', 'Saldo awal', 'adjustment', [
            new JournalLineData($bank, '100'), new JournalLineData($this->acc($h->id, '3100'), '0', '100'),
        ], $user->id, idempotencyKey: 'abc-123');

        $first = app(JournalPoster::class)->post($command);
        $second = app(JournalPoster::class)->post($command);

        $this->assertSame($first->transactionId, $second->transactionId);
        $this->assertSame($first->journalEntryId, $second->journalEntryId);
        $this->assertSame(1, Transaction::query()->where('household_id', $h->id)->where('idempotency_key', 'abc-123')->count());
        $this->assertSame(1, DB::table('journal_entries')->where('household_id', $h->id)->count());
        $this->assertSame('100.0000', $this->net($bank));
    }

    public function test_idempotency_key_sama_di_rumah_tangga_lain_adalah_transaksi_terpisah(): void
    {
        [$userA, $hA] = $this->ownerWithHousehold('Pemilik A');
        [$userB, $hB] = $this->ownerWithHousehold('Pemilik B');
        $mk = fn ($h, $u) => new PostJournal($h->id, '2026-03-05', 'Awal', 'adjustment', [
            new JournalLineData($this->acc($h->id, '1100'), '10'), new JournalLineData($this->acc($h->id, '3100'), '0', '10'),
        ], $u->id, idempotencyKey: 'sama');

        $a = app(JournalPoster::class)->post($mk($hA, $userA));
        $b = app(JournalPoster::class)->post($mk($hB, $userB));

        $this->assertNotSame($a->transactionId, $b->transactionId);
    }

    public function test_draf_dengan_idempotency_key_sama_tidak_diduplikasi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $data = ['type' => 'expense', 'amount' => '20000', 'occurred_on' => '2026-03-05', 'description' => 'Kopi', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100')];
        $svc = app(TransactionService::class);

        [$a, $createdA] = $svc->create($h->id, $user->id, $data, 'offline-1');
        [$b, $createdB] = $svc->create($h->id, $user->id, $data, 'offline-1');

        $this->assertTrue($createdA);
        $this->assertFalse($createdB);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, Transaction::query()->where('household_id', $h->id)->count());
    }

    public function test_posting_ke_periode_terkunci_atau_ditutup_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $periods = app(PeriodService::class);
        $period = $periods->create($h->id, $user->id, 'Maret 2026', '2026-03-01', '2026-03-31');

        $periods->close($h->id, $period->id, $user->id);
        $draft = $this->draftTx($h->id, $user, ['type' => 'income', 'amount' => '10', 'occurred_on' => '2026-03-15', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')]);
        try {
            app(TransactionService::class)->post($h->id, $draft->id, $user->id, true);
            $this->fail('periode ditutup seharusnya menolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('ditutup', $e->getMessage());
        }

        $periods->reopen($h->id, $period->id, $user->id);
        app(TransactionService::class)->post($h->id, $draft->id, $user->id, true);
        $this->assertSame('posted', Transaction::query()->findOrFail($draft->id)->status);

        $periods->lock($h->id, $period->id, $user->id);
        try {
            $periods->reopen($h->id, $period->id, $user->id);
            $this->fail('periode terkunci tidak boleh dibuka');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(DomainRuleViolation::class);
        $this->expectExceptionMessage('terkunci');
        app(JournalPoster::class)->post(new PostJournal($h->id, '2026-03-20', 'Telat', 'adjustment', [
            new JournalLineData($bank, '1'), new JournalLineData($this->acc($h->id, '3100'), '0', '1'),
        ], $user->id));
    }

    public function test_kontrak_poster_menolak_akun_tidak_valid(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [$other, $hOther] = $this->ownerWithHousehold('Rumah Lain');
        $bank = $this->bank($h->id, $user);
        $equity = $this->acc($h->id, '3100');
        $poster = app(JournalPoster::class);
        $make = fn (array $lines, string $type = 'adjustment') => new PostJournal($h->id, '2026-03-05', 'Uji', $type, $lines, $user->id);

        $cases = [
            'tidak seimbang' => [new JournalLineData($bank, '100'), new JournalLineData($equity, '0', '90')],
            'akun grup' => [new JournalLineData($this->acc($h->id, '1000'), '100'), new JournalLineData($equity, '0', '100')],
            'akun rumah tangga lain' => [new JournalLineData($this->acc($hOther->id, '1100'), '100'), new JournalLineData($equity, '0', '100')],
            'satu baris' => [new JournalLineData($bank, '100')],
            'debit dan kredit sekaligus' => [new JournalLineData($bank, '100', '100'), new JournalLineData($equity, '0', '0')],
        ];
        foreach ($cases as $label => $lines) {
            try {
                $poster->post($make($lines));
                $this->fail("{$label} seharusnya ditolak");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }

        DB::table('accounts')->where('id', $bank)->update(['is_active' => false]);
        try {
            $poster->post($make([new JournalLineData($bank, '100'), new JournalLineData($equity, '0', '100')]));
            $this->fail('akun nonaktif seharusnya ditolak');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }

        DB::table('accounts')->where('id', $bank)->update(['is_active' => true, 'currency' => 'USD']);
        try {
            $poster->post($make([new JournalLineData($bank, '100'), new JournalLineData($equity, '0', '100')]));
            $this->fail('mata uang berbeda seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('Mata uang', $e->getMessage());
        }

        $this->assertSame(0, DB::table('journal_entries')->where('household_id', $h->id)->count());
        $this->assertSame(0, Transaction::query()->where('household_id', $h->id)->count());
    }

    public function test_kontrak_poster_membuat_transaksi_bertipe_asset_acquisition_dan_menolak_beban(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->income($h->id, $user, $bank, '10000000');

        $posted = app(JournalPoster::class)->post(new PostJournal(
            $h->id, '2026-03-10', 'Laptop', 'asset_acquisition',
            [new JournalLineData($this->acc($h->id, '1510'), '8000000'), new JournalLineData($bank, '0', '8000000')],
            $user->id, idempotencyKey: 'asset-1', sourceType: 'asset', sourceId: (string) Str::uuid7(),
        ));
        $tx = Transaction::query()->findOrFail($posted->transactionId);
        $this->assertSame('asset_acquisition', $tx->type);
        $this->assertSame('posted', $tx->status);
        $this->assertSame('asset', $tx->source_type);

        $this->expectException(DomainRuleViolation::class);
        app(JournalPoster::class)->post(new PostJournal(
            $h->id, '2026-03-10', 'Laptop sebagai beban', 'asset_acquisition',
            [new JournalLineData($this->acc($h->id, '5100'), '8000000'), new JournalLineData($bank, '0', '8000000')], $user->id,
        ));
    }

    public function test_penautan_aset_pada_transaksi_posted_diizinkan_tetapi_perubahan_lain_tidak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $posted = $this->income($h->id, $user, $this->bank($h->id, $user), '10');
        $reader = app(TransactionReader::class);
        $assetId = (string) Str::uuid7();

        $reader->linkAsset($h->id, $posted->transactionId, $assetId);
        $reader->linkAsset($h->id, $posted->transactionId, $assetId); // idempoten

        $this->assertSame($assetId, $reader->find($h->id, $posted->transactionId)?->assetId);
        $this->expectException(DomainRuleViolation::class);
        $reader->linkAsset($h->id, $posted->transactionId, (string) Str::uuid7());
    }

    public function test_pembaca_transaksi_membatasi_ke_rumah_tangga(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [, $hOther] = $this->ownerWithHousehold('Lain');
        $posted = $this->income($h->id, $user, $this->bank($h->id, $user), '10');
        $reader = app(TransactionReader::class);

        $this->assertNotNull($reader->find($h->id, $posted->transactionId));
        $this->assertNull($reader->find($hOther->id, $posted->transactionId));
        $this->assertNull($reader->find($h->id, 'bukan-uuid'));
        $this->assertSame($posted->journalEntryId, $reader->find($h->id, $posted->transactionId)?->journalEntryId);
    }

    public function test_pembaca_pengeluaran_aktivitas(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $activity = (string) Str::uuid7();
        $this->postedTx($h->id, $user, ['type' => 'expense', 'amount' => '300000', 'description' => 'Tiket', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5800'), 'activity_id' => $activity]);
        $this->draftTx($h->id, $user, ['type' => 'expense', 'amount' => '1', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5800'), 'activity_id' => $activity]); // draf: tidak dihitung

        $expenses = app(ActivityExpenseReader::class)->expensesFor($h->id, $activity);

        $this->assertCount(1, $expenses);
        $this->assertSame('300000.0000', $expenses[0]->amount);
        $this->assertSame('Aktivitas Keluarga', $expenses[0]->accountName);
        $this->assertSame([], app(ActivityExpenseReader::class)->expensesFor($h->id, (string) Str::uuid7()));
    }

    public function test_person_alokasi_harus_anggota_aktif_rumah_tangga(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $stranger = World::user('Orang Asing');
        $bank = $this->bank($h->id, $user);

        $this->expectException(DomainRuleViolation::class);
        $this->expense($h->id, $user, $bank, '10', personId: World::personId($stranger));
    }
}
