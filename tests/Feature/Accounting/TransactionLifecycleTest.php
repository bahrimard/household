<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Application\CounterpartyService;
use App\Modules\Accounting\Application\OpeningBalanceService;
use App\Modules\Accounting\Application\ReportService;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Models\Counterparty;
use App\Modules\Accounting\Models\Transaction;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class TransactionLifecycleTest extends FeatureTestCase
{
    use FinanceFixtures;

    public function test_transfer_tidak_menaikkan_pendapatan_atau_beban(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $wallet = $this->acc($h->id, '1300');
        $this->income($h->id, $user, $bank, '1000000');

        $this->postedTx($h->id, $user, ['type' => 'transfer', 'amount' => '400000', 'from_account_id' => $bank, 'to_account_id' => $wallet, 'description' => 'Top up']);

        $is = app(ReportService::class)->incomeStatement($h->id, '2026-03-01', '2026-03-31');
        $this->assertSame('1000000.0000', $is['total_income']);
        $this->assertSame('0.0000', $is['total_expenses']);
        $this->assertSame('600000.0000', $this->net($bank));
        $this->assertSame('400000.0000', $this->net($wallet));
        $this->assertSame(0, DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('transactions as t', 't.id', '=', 'e.transaction_id')
            ->where('t.type', 'transfer')->whereIn('a.type', ['income', 'expense'])->count());
    }

    public function test_transfer_ke_akun_pendapatan_atau_beban_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);

        $this->expectException(DomainRuleViolation::class);
        $this->draftTx($h->id, $user, ['type' => 'transfer', 'amount' => '10', 'from_account_id' => $bank, 'to_account_id' => $this->acc($h->id, '5100')]);
    }

    public function test_pembelian_aset_tidak_menjadi_beban_tetapi_menambah_aset(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->income($h->id, $user, $bank, '10000000');

        $this->postedTx($h->id, $user, ['type' => 'purchase', 'amount' => '8000000', 'description' => 'Laptop', 'from_account_id' => $bank, 'to_account_id' => $this->acc($h->id, '1510')]);

        $is = app(ReportService::class)->incomeStatement($h->id, '2026-03-01', '2026-03-31');
        $this->assertSame('0.0000', $is['total_expenses']);
        $this->assertSame('8000000.0000', $this->net($this->acc($h->id, '1510')));
        $this->assertSame('2000000.0000', $this->net($bank));
    }

    public function test_pembelian_dengan_kategori_beban_atau_ke_akun_beban_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);

        $this->expectException(DomainRuleViolation::class);
        $this->draftTx($h->id, $user, ['type' => 'purchase', 'amount' => '10', 'from_account_id' => $bank, 'to_account_id' => $this->acc($h->id, '5100')]);
    }

    public function test_pinjaman_pelunasan_piutang_dan_utang_membentuk_jurnal_yang_benar(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);

        $this->postedTx($h->id, $user, ['type' => 'loan', 'amount' => '5000000', 'from_account_id' => $this->acc($h->id, '2200'), 'to_account_id' => $bank]);
        $this->assertSame('5000000.0000', $this->net($bank));
        $this->assertSame('-5000000.0000', $this->net($this->acc($h->id, '2200')));

        $this->postedTx($h->id, $user, ['type' => 'debt_repayment', 'amount' => '1000000', 'from_account_id' => $bank, 'to_account_id' => $this->acc($h->id, '2200')]);
        $this->assertSame('4000000.0000', $this->net($bank));
        $this->assertSame('-4000000.0000', $this->net($this->acc($h->id, '2200')));

        $this->postedTx($h->id, $user, ['type' => 'payable', 'amount' => '250000', 'description' => 'Tagihan listrik', 'to_account_id' => $this->acc($h->id, '2900'), 'category_account_id' => $this->acc($h->id, '5300')]);
        $this->assertSame('250000.0000', $this->net($this->acc($h->id, '5300')));
        $this->assertSame('-250000.0000', $this->net($this->acc($h->id, '2900')));

        $this->postedTx($h->id, $user, ['type' => 'receivable', 'amount' => '700000', 'description' => 'Sewa belum dibayar', 'to_account_id' => $this->acc($h->id, '1900'), 'category_account_id' => $this->acc($h->id, '4400')]);
        $this->assertSame('700000.0000', $this->net($this->acc($h->id, '1900')));

        $this->postedTx($h->id, $user, ['type' => 'sale', 'amount' => '300000', 'description' => 'Jual barang bekas', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4200')]);
        $this->assertSame('4300000.0000', $this->net($bank));
    }

    public function test_siklus_draf_submit_approve_post(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $member = World::member($h, $owner, 'member');
        $bank = $this->bank($h->id, $owner);
        $svc = app(TransactionService::class);

        $tx = $this->draftTx($h->id, $member, ['type' => 'expense', 'amount' => '500000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100')]);
        $this->assertSame('draft', $tx->status);

        $svc->submit($h->id, $tx->id, $member->id);
        $this->assertSame('pending', Transaction::query()->findOrFail($tx->id)->status);

        try {
            $svc->post($h->id, $tx->id, $member->id, false); // member tanpa hak setujui
            $this->fail('pending belum disetujui tidak boleh diposting');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('persetujuan', $e->getMessage());
        }

        $svc->approve($h->id, $tx->id, $owner->id);
        $this->assertSame($owner->id, Transaction::query()->findOrFail($tx->id)->approved_by);
        $posted = $svc->post($h->id, $tx->id, $member->id, false);

        $this->assertSame('posted', Transaction::query()->findOrFail($tx->id)->status);
        $this->assertNotEmpty($posted->journalEntryId);
        $this->assertSame('-500000.0000', $this->net($bank));
        foreach (['submitted', 'approved', 'posted'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => "finance.transaction.{$action}", 'subject_id' => $tx->id]);
        }
    }

    public function test_pemosting_berhak_menyetujui_menyetujui_otomatis_dan_posting_dua_kali_idempoten(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $owner);
        $svc = app(TransactionService::class);
        $tx = $this->draftTx($h->id, $owner, ['type' => 'income', 'amount' => '100', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')]);
        $svc->submit($h->id, $tx->id, $owner->id);

        $first = $svc->post($h->id, $tx->id, $owner->id, true);
        $second = $svc->post($h->id, $tx->id, $owner->id, true);

        $this->assertSame($first->journalEntryId, $second->journalEntryId);
        $this->assertSame(1, DB::table('journal_entries')->where('transaction_id', $tx->id)->count());
        $this->assertSame($owner->id, Transaction::query()->findOrFail($tx->id)->approved_by);
    }

    public function test_kembalikan_pending_ke_draf_menghapus_persetujuan_dan_draf_dapat_diubah_dihapus(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $svc = app(TransactionService::class);
        $tx = $this->draftTx($h->id, $user, ['type' => 'expense', 'amount' => '10', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100')]);
        $svc->submit($h->id, $tx->id, $user->id);
        $svc->approve($h->id, $tx->id, $user->id);
        $svc->returnToDraft($h->id, $tx->id, $user->id);

        $fresh = Transaction::query()->findOrFail($tx->id);
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->approved_by);

        $updated = $svc->update($h->id, $tx->id, $user->id, ['type' => 'expense', 'amount' => '75000.5', 'occurred_on' => '2026-03-07', 'description' => 'Diubah', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5200')]);
        $this->assertSame('75000.5000', bcadd((string) $updated->amount, '0', 4));
        $this->assertSame($this->acc($h->id, '5200'), $updated->category_account_id);

        $svc->delete($h->id, $tx->id, $user->id);
        $this->assertNull(Transaction::query()->find($tx->id));
    }

    public function test_transaksi_posted_tidak_dapat_dihapus_lewat_service(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $posted = $this->income($h->id, $user, $this->bank($h->id, $user), '10');

        $this->expectException(DomainRuleViolation::class);
        app(TransactionService::class)->delete($h->id, $posted->transactionId, $user->id);
    }

    public function test_formulir_lanjutan_jurnal_eksplisit_diposting_dan_tidak_seimbang_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $svc = app(TransactionService::class);
        $base = ['type' => 'adjustment', 'occurred_on' => '2026-03-31', 'description' => 'Penyesuaian'];

        try {
            $svc->create($h->id, $user->id, $base + ['lines' => [
                ['account_id' => $bank, 'debit' => '100'], ['account_id' => $this->acc($h->id, '4900'), 'credit' => '99'],
            ]]);
            $this->fail('tidak seimbang');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('tidak seimbang', $e->getMessage());
        }

        [$tx] = $svc->create($h->id, $user->id, $base + ['lines' => [
            ['account_id' => $bank, 'debit' => '100'], ['account_id' => $this->acc($h->id, '4900'), 'credit' => '60'], ['account_id' => $this->acc($h->id, '4600'), 'credit' => '40', 'memo' => 'hadiah'],
        ]]);
        $this->assertTrue($tx->is_advanced);
        $this->assertSame('100.0000', bcadd((string) $tx->amount, '0', 4));
        $this->assertSame(3, DB::table('transaction_lines')->where('transaction_id', $tx->id)->count());

        $svc->post($h->id, $tx->id, $user->id, true);
        $this->assertSame(3, DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->where('e.transaction_id', $tx->id)->count());
        $this->assertSame('100.0000', $this->net($bank));
    }

    public function test_adjustment_tanpa_baris_dan_tipe_aset_tanpa_baris_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();

        foreach (['adjustment', 'asset_acquisition', 'asset_disposal'] as $type) {
            try {
                $this->draftTx($h->id, $user, ['type' => $type, 'amount' => '10']);
                $this->fail("{$type} tanpa baris seharusnya ditolak");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_alokasi_anggota_tersimpan_pada_baris_jurnal(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $member = World::member($h, $owner, 'member');
        $bank = $this->bank($h->id, $owner);
        $personId = World::personId($member);

        $posted = $this->expense($h->id, $owner, $bank, '90000', personId: $personId);

        $this->assertSame(2, DB::table('journal_lines')->where('journal_entry_id', $posted->journalEntryId)->where('person_id', $personId)->count());
        $allocation = app(ReportService::class)->memberAllocation($h->id, '2026-03-01', '2026-03-31');
        $this->assertSame($personId, $allocation[0]['person_id']);
        $this->assertSame('90000.0000', $allocation[0]['expenses']);
    }

    public function test_validasi_input_tanggal_jumlah_dan_deskripsi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $ok = ['type' => 'income', 'amount' => '10', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')];

        foreach ([
            'tanggal' => ['occurred_on' => '2026-02-30'],
            'jumlah nol' => ['amount' => '0'],
            'jumlah negatif' => ['amount' => '-5'],
            'jumlah huruf' => ['amount' => 'seribu'],
            'deskripsi kosong' => ['description' => '  '],
            'metode bayar' => ['payment_method' => 'barter'],
            'akun tidak ada' => ['to_account_id' => '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa'],
            'tipe' => ['type' => 'ngawur'],
        ] as $label => $override) {
            try {
                $this->draftTx($h->id, $user, $override + $ok);
                $this->fail("{$label} seharusnya ditolak");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, Transaction::query()->where('household_id', $h->id)->count());
    }

    public function test_akun_dan_lawan_transaksi_rumah_tangga_lain_ditolak_pada_transaksi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [$other, $hOther] = $this->ownerWithHousehold('Lain');
        $bank = $this->bank($h->id, $user);
        $foreignCounterparty = app(CounterpartyService::class)->create($hOther->id, $other->id, ['name' => 'Toko Asing', 'type' => 'vendor']);

        try {
            $this->draftTx($h->id, $user, ['type' => 'income', 'amount' => '10', 'to_account_id' => $this->acc($hOther->id, '1100'), 'category_account_id' => $this->acc($h->id, '4100')]);
            $this->fail('akun asing');
        } catch (DomainRuleViolation) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(DomainRuleViolation::class);
        $this->draftTx($h->id, $user, ['type' => 'income', 'amount' => '10', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100'), 'counterparty_id' => $foreignCounterparty->id]);
    }

    public function test_saldo_awal_membentuk_satu_jurnal_seimbang_ke_ekuitas_3100(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);

        $posted = app(OpeningBalanceService::class)->record($h->id, $user->id, '2026-01-01', [
            $bank => '15000000', $this->acc($h->id, '1100') => '500000', $this->acc($h->id, '2300') => '4000000', $this->acc($h->id, '1500') => '0',
        ]);

        $this->assertSame('15000000.0000', $this->net($bank));
        $this->assertSame('-4000000.0000', $this->net($this->acc($h->id, '2300')));
        $this->assertSame('-11500000.0000', $this->net($this->acc($h->id, '3100')));
        $this->assertSame(4, DB::table('journal_lines')->where('journal_entry_id', $posted->journalEntryId)->count());
        $bs = app(ReportService::class)->balanceSheet($h->id, '2026-03-31');
        $this->assertTrue($bs['balanced']);
        $this->assertSame('11500000.0000', $bs['net_worth']);
    }

    public function test_saldo_awal_menolak_akun_beban_nol_semua_dan_akun_asing(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [, $hOther] = $this->ownerWithHousehold('Lain');
        $svc = app(OpeningBalanceService::class);

        foreach ([
            [$this->acc($h->id, '5100') => '10'],
            [$this->acc($h->id, '1100') => '0'],
            [$this->acc($hOther->id, '1100') => '10'],
            [$this->acc($h->id, '1100') => '-5'],
        ] as $balances) {
            try {
                $svc->record($h->id, $user->id, '2026-01-01', $balances);
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_lawan_transaksi_dibuat_dinonaktifkan_dan_tervalidasi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(CounterpartyService::class);

        $c = $svc->create($h->id, $user->id, ['name' => 'Toko Sumber Rejeki', 'type' => 'vendor']);
        $this->postedTx($h->id, $user, ['type' => 'expense', 'amount' => '10', 'from_account_id' => $this->bank($h->id, $user), 'category_account_id' => $this->acc($h->id, '5100'), 'counterparty_id' => $c->id]);
        $svc->setActive($h->id, $c->id, $user->id, false);
        $this->assertFalse(Counterparty::query()->findOrFail($c->id)->is_active);

        $this->expectException(DomainRuleViolation::class);
        $svc->create($h->id, $user->id, ['name' => '', 'type' => 'vendor']);
    }
}
