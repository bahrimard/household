<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Application\ImportService;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Models\ImportBatch;
use App\Modules\Accounting\Models\ImportRow;
use App\Modules\Accounting\Models\Transaction;
use App\Shared\Domain\DomainRuleViolation;
use App\Shared\Support\Spreadsheet\TabularExport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;

final class ImportTest extends FeatureTestCase
{
    use FinanceFixtures;

    private function csv(string $content, string $name = 'mutasi.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    private function sampleCsv(): string
    {
        return implode("\n", [
            'Tanggal,Keterangan,Jumlah,Kategori',
            '2026-03-01,Gaji Maret,"10.000.000",Gaji',
            '2026-03-02,Belanja bulanan,"-1.250.000",Makanan',
            '2026-03-03,Bensin,-50000,5200',
            '2026-03-02,Belanja bulanan,"-1.250.000",Makanan',  // duplikat dalam berkas
            '31/02/2026,Tanggal rusak,-1000,Makanan',          // galat tanggal
            '2026-03-04,Kategori salah,-1000,Tidak ada',        // galat kategori
        ]);
    }

    private function preview(string $householdId, $user, string $bankId, string $csv): ImportBatch
    {
        $svc = app(ImportService::class);
        $batch = $svc->upload($householdId, $user->id, $this->csv($csv));

        return $svc->mapAndPreview($householdId, $batch->id, $batch->mapping, ['default_account_id' => $bankId]);
    }

    public function test_upload_menebak_pemetaan_dan_menyimpan_baris_mentah(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $batch = app(ImportService::class)->upload($h->id, $user->id, $this->csv($this->sampleCsv()));

        $this->assertSame('uploaded', $batch->status);
        $this->assertSame(6, $batch->total_rows);
        $this->assertSame('Tanggal', $batch->mapping['date']);
        $this->assertSame('Keterangan', $batch->mapping['description']);
        $this->assertSame('Jumlah', $batch->mapping['amount']);
        $this->assertSame('Kategori', $batch->mapping['category']);
        $this->assertNull($batch->mapping['type']);
        $this->assertSame(2, ImportRow::query()->where('import_batch_id', $batch->id)->orderBy('row_no')->value('row_no'));
    }

    public function test_pratinjau_memvalidasi_mendeteksi_duplikat_dan_melaporkan_galat(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);

        $batch = $this->preview($h->id, $user, $bank, $this->sampleCsv());

        $this->assertSame('previewed', $batch->status);
        $this->assertSame([3, 1, 2], [$batch->valid_rows, $batch->duplicate_rows, $batch->error_rows]);
        $rows = ImportRow::query()->where('import_batch_id', $batch->id)->orderBy('row_no')->get()->keyBy('row_no');
        $this->assertSame('valid', $rows[2]->status);
        $this->assertSame('income', $rows[2]->parsed['type']);
        $this->assertSame('10000000.0000', $rows[2]->parsed['amount']);
        $this->assertSame('expense', $rows[3]->parsed['type']);
        $this->assertSame($this->acc($h->id, '5200'), $rows[4]->parsed['category_account_id']);
        $this->assertSame('duplicate', $rows[5]->status);
        $this->assertStringContainsString('baris 3', $rows[5]->errors[0]);
        $this->assertSame('error', $rows[6]->status);
        $this->assertStringContainsString('Tanggal tidak valid', $rows[6]->errors[0]);
        $this->assertSame('error', $rows[7]->status);
        $this->assertStringContainsString('Kategori tidak ditemukan', $rows[7]->errors[0]);
        $this->assertSame(0, Transaction::query()->where('household_id', $h->id)->count(), 'pratinjau tidak boleh membuat transaksi');

        $report = app(ImportService::class)->errorReport($batch);
        $this->assertCount(3, $report);
    }

    public function test_commit_membuat_transaksi_draf_terhubung_ke_batch_dan_dapat_diposting(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $batch = $this->preview($h->id, $user, $bank, $this->sampleCsv());

        $committed = app(ImportService::class)->commit($h->id, $user->id, $batch->id);

        $this->assertSame('committed', $committed->status);
        $this->assertSame(3, $committed->committed_rows);
        $transactions = Transaction::query()->where('import_batch_id', $batch->id)->get();
        $this->assertCount(3, $transactions);
        foreach ($transactions as $t) {
            $this->assertSame('draft', $t->status);
            $this->assertNotNull($t->import_hash);
        }
        $this->assertSame(3, ImportRow::query()->where('import_batch_id', $batch->id)->where('status', 'imported')->whereNotNull('transaction_id')->count());
        $this->assertSame(0, DB::table('journal_entries')->where('household_id', $h->id)->count());

        $salary = $transactions->firstWhere('description', 'Gaji Maret');
        app(TransactionService::class)->post($h->id, $salary->id, $user->id, true);
        $this->assertSame('10000000.0000', $this->net($bank));
    }

    public function test_commit_dua_kali_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $batch = $this->preview($h->id, $user, $this->bank($h->id, $user), $this->sampleCsv());
        app(ImportService::class)->commit($h->id, $user->id, $batch->id);

        $this->expectException(DomainRuleViolation::class);
        app(ImportService::class)->commit($h->id, $user->id, $batch->id);
    }

    public function test_commit_sebelum_pratinjau_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $batch = app(ImportService::class)->upload($h->id, $user->id, $this->csv($this->sampleCsv()));

        $this->expectException(DomainRuleViolation::class);
        app(ImportService::class)->commit($h->id, $user->id, $batch->id);
    }

    public function test_rollback_menghapus_draf_dan_ditolak_bila_ada_yang_diposting(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $svc = app(ImportService::class);

        $batch = $this->preview($h->id, $user, $bank, $this->sampleCsv());
        $svc->commit($h->id, $user->id, $batch->id);
        $rolled = $svc->rollback($h->id, $user->id, $batch->id);
        $this->assertSame('rolled_back', $rolled->status);
        $this->assertSame(0, Transaction::query()->where('household_id', $h->id)->count());
        $this->assertSame(0, ImportRow::query()->where('import_batch_id', $batch->id)->whereNotNull('transaction_id')->count());

        // batch kedua: satu transaksi diposting → rollback ditolak, tidak ada yang terhapus
        $second = $this->preview($h->id, $user, $bank, "Tanggal,Keterangan,Jumlah\n2026-04-01,Gaji April,5000000\n2026-04-02,Kopi,-20000");
        $svc->commit($h->id, $user->id, $second->id);
        $first = Transaction::query()->where('import_batch_id', $second->id)->where('description', 'Gaji April')->firstOrFail();
        app(TransactionService::class)->post($h->id, $first->id, $user->id, true);

        try {
            $svc->rollback($h->id, $user->id, $second->id);
            $this->fail('rollback seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('sudah diposting', $e->getMessage());
        }
        $this->assertSame(2, Transaction::query()->where('import_batch_id', $second->id)->count());
        $this->assertSame('committed', ImportBatch::query()->findOrFail($second->id)->status);
    }

    public function test_duplikat_terhadap_transaksi_yang_sudah_ada_dideteksi_dan_dapat_disertakan(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->postedTx($h->id, $user, ['type' => 'expense', 'amount' => '20000', 'occurred_on' => '2026-04-02', 'description' => 'Kopi', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5900')]);

        $batch = $this->preview($h->id, $user, $bank, "Tanggal,Keterangan,Jumlah\n2026-04-02,kopi,-20000\n2026-04-03,Teh,-15000");

        $this->assertSame([1, 1], [$batch->valid_rows, $batch->duplicate_rows]);
        $committed = app(ImportService::class)->commit($h->id, $user->id, $batch->id, includeDuplicates: true);
        $this->assertSame(2, $committed->committed_rows);
    }

    public function test_impor_xlsx_dengan_kolom_tipe_dan_transfer(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $path = TabularExport::write('xlsx', ['Date', 'Description', 'Amount', 'Type', 'Category', 'Reference'], [
            ['2026-05-01', 'Freelance', '2500000', 'Pemasukan', '4300', 'INV-1'],
            ['2026-05-02', 'Listrik', '450000', 'Pengeluaran', 'Utilitas', ''],
            ['2026-05-03', 'Tarik tunai', '300000', 'Transfer', '1100', ''],
        ]);
        $file = new UploadedFile($path, 'impor.xlsx', null, null, true);

        $svc = app(ImportService::class);
        $batch = $svc->upload($h->id, $user->id, $file);
        $batch = $svc->mapAndPreview($h->id, $batch->id, $batch->mapping, ['default_account_id' => $bank]);

        $this->assertSame('xlsx', $batch->format);
        $this->assertSame([3, 0, 0], [$batch->valid_rows, $batch->duplicate_rows, $batch->error_rows]);
        $svc->commit($h->id, $user->id, $batch->id);
        $transfer = Transaction::query()->where('import_batch_id', $batch->id)->where('type', 'transfer')->firstOrFail();
        $this->assertSame($bank, $transfer->from_account_id);
        $this->assertSame($this->acc($h->id, '1100'), $transfer->to_account_id);
        $this->assertSame('INV-1', Transaction::query()->where('import_batch_id', $batch->id)->where('type', 'income')->value('reference_no'));
    }

    public function test_berkas_tidak_valid_ditolak(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(ImportService::class);

        foreach ([
            'ekstensi' => UploadedFile::fake()->createWithContent('data.txt', "a,b\n1,2"),
            'xlsx palsu' => UploadedFile::fake()->createWithContent('data.xlsx', 'ini bukan zip'),
            'kosong' => UploadedFile::fake()->createWithContent('data.csv', ''),
            'hanya judul' => UploadedFile::fake()->createWithContent('data.csv', "Tanggal,Jumlah\n"),
            'biner di csv' => UploadedFile::fake()->createWithContent('data.csv', "\x00\x01\x02\xFF\xFE binary"),
            'terlalu besar' => UploadedFile::fake()->create('besar.csv', 6000, 'text/csv'),
        ] as $label => $file) {
            try {
                $svc->upload($h->id, $user->id, $file);
                $this->fail("{$label} seharusnya ditolak");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, ImportBatch::query()->count());
    }

    public function test_pemetaan_wajib_tanggal_jumlah_dan_akun(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(ImportService::class);
        $batch = $svc->upload($h->id, $user->id, $this->csv($this->sampleCsv()));

        foreach ([
            [['date' => null, 'amount' => 'Jumlah'], ['default_account_id' => $this->bank($h->id, $user)]],
            [['date' => 'Tanggal', 'amount' => 'Jumlah'], []], // tanpa akun bawaan dan tanpa kolom akun
            [['date' => 'Tanggal', 'amount' => 'Jumlah'], ['default_account_id' => '019aaaaa-aaaa-7aaa-8aaa-aaaaaaaaaaaa']],
        ] as [$mapping, $options]) {
            try {
                $svc->mapAndPreview($h->id, $batch->id, $mapping, $options);
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_riwayat_impor_dan_buang_batch_belum_commit(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $svc = app(ImportService::class);
        $a = $svc->upload($h->id, $user->id, $this->csv($this->sampleCsv(), 'a.csv'));
        $svc->upload($h->id, $user->id, $this->csv($this->sampleCsv(), 'b.csv'));

        $this->assertCount(2, $svc->history($h->id));
        $svc->discard($h->id, $user->id, $a->id);
        $this->assertCount(1, $svc->history($h->id));
        $this->assertSame(0, ImportRow::query()->where('import_batch_id', $a->id)->count());
    }

    public function test_batch_rumah_tangga_lain_tidak_dapat_diakses_lewat_service(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        [, $hOther] = $this->ownerWithHousehold('Lain');
        $batch = app(ImportService::class)->upload($h->id, $user->id, $this->csv($this->sampleCsv()));

        $this->assertNull(app(ImportService::class)->find($hOther->id, $batch->id));
        $this->expectException(DomainRuleViolation::class);
        app(ImportService::class)->commit($hOther->id, $user->id, $batch->id);
    }
}
