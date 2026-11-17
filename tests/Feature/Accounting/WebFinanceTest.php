<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Application\ImportService;
use App\Modules\Accounting\Application\ReconciliationService;
use App\Modules\Accounting\Models\Transaction;
use App\Modules\Accounting\Models\TransactionAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class WebFinanceTest extends FeatureTestCase
{
    use FinanceFixtures;

    public function test_semua_halaman_keuangan_dapat_dibuka_pemilik(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $posted = $this->income($h->id, $user, $bank, '1000000', now()->format('Y-m-d'));

        foreach ([
            '/finance', '/finance/transactions', '/finance/transactions/create', '/finance/transactions/create?mode=advanced',
            "/finance/transactions/{$posted->transactionId}", '/finance/accounts', "/finance/accounts/{$bank}",
            '/finance/reports/balance-sheet', '/finance/reports/income-statement', '/finance/reports/cash-flow',
            '/finance/reports/trial-balance', '/finance/reports/journal', '/finance/periods', '/finance/import',
            '/finance/reconciliations', '/finance/budgets', '/finance/recurring', '/finance/opening-balance', '/finance/counterparties',
        ] as $url) {
            $this->actingAs($user)->get($url)->assertOk();
            app('auth')->forgetGuards();
        }
    }

    public function test_dasbor_menampilkan_angka_dan_menu_keuangan_muncul_di_navigasi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $this->income($h->id, $user, $this->bank($h->id, $user), '2500000', now()->format('Y-m-d'));

        $this->actingAs($user)->get('/finance')->assertOk()->assertSee('Rp 2.500.000')->assertSee('Kekayaan bersih')->assertSee('Tingkat tabungan');
        $this->actingAs($user)->get('/')->assertOk()->assertSee('Keuangan bulan ini')->assertSee('Keuangan');
    }

    public function test_form_sederhana_membuat_draf_lalu_posting_dan_void_lewat_web(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->actingAs($user);

        $response = $this->post('/finance/transactions', [
            'type' => 'expense', 'occurred_on' => '2026-03-05', 'description' => 'Belanja pasar', 'amount' => '125000',
            'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100'), 'post' => '0',
        ]);
        $tx = Transaction::query()->where('household_id', $h->id)->firstOrFail();
        $response->assertRedirect(route('finance.transactions.show', $tx->id));
        $this->assertSame('draft', $tx->status);

        $this->get("/finance/transactions/{$tx->id}/edit")->assertOk()->assertSee('Belanja pasar');
        $this->put("/finance/transactions/{$tx->id}", ['type' => 'expense', 'occurred_on' => '2026-03-05', 'description' => 'Belanja pasar (revisi)', 'amount' => '130000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100')])->assertRedirect();
        $this->assertSame('Belanja pasar (revisi)', Transaction::query()->findOrFail($tx->id)->description);

        $this->post("/finance/transactions/{$tx->id}/post")->assertRedirect();
        $this->assertSame('posted', Transaction::query()->findOrFail($tx->id)->status);
        $this->get("/finance/transactions/{$tx->id}/edit")->assertRedirect(); // posted tidak dapat diedit
        $this->put("/finance/transactions/{$tx->id}", ['type' => 'expense', 'occurred_on' => '2026-03-05', 'description' => 'curang', 'amount' => '1', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100')])->assertSessionHasErrors();
        $this->assertSame('Belanja pasar (revisi)', Transaction::query()->findOrFail($tx->id)->description);

        $this->post("/finance/transactions/{$tx->id}/void", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post("/finance/transactions/{$tx->id}/void", ['reason' => 'Salah input'])->assertRedirect();
        $this->assertSame('voided', Transaction::query()->findOrFail($tx->id)->status);
        $this->get("/finance/transactions/{$tx->id}")->assertOk()->assertSee('Di-void')->assertSee('Jurnal pembalik');
    }

    public function test_simpan_dan_posting_sekaligus_serta_validasi_error_kembali_ke_form(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->actingAs($user);

        $this->post('/finance/transactions', [
            'type' => 'income', 'occurred_on' => '2026-03-01', 'description' => 'Gaji', 'amount' => '9000000',
            'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100'), 'post' => '1',
        ])->assertRedirect();
        $this->assertSame('posted', Transaction::query()->where('household_id', $h->id)->firstOrFail()->status);

        $this->post('/finance/transactions', ['type' => 'income', 'occurred_on' => '2026-03-01', 'description' => 'Tanpa akun', 'amount' => '1'])->assertSessionHasErrors();
        $this->post('/finance/transactions', ['type' => 'bukan-tipe', 'occurred_on' => 'kemarin', 'description' => ''])->assertSessionHasErrors(['type', 'occurred_on', 'description']);
        $this->assertSame(1, Transaction::query()->where('household_id', $h->id)->count());
    }

    public function test_formulir_lanjutan_menyimpan_baris_jurnal(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $this->actingAs($user);

        $this->post('/finance/transactions', [
            'type' => 'adjustment', 'occurred_on' => '2026-03-31', 'description' => 'Penyesuaian kas', 'post' => '1',
            'lines' => [['account_id' => $bank, 'debit' => '250', 'credit' => ''], ['account_id' => $this->acc($h->id, '4900'), 'debit' => '', 'credit' => '250']],
        ])->assertRedirect();

        $tx = Transaction::query()->where('household_id', $h->id)->firstOrFail();
        $this->assertTrue($tx->is_advanced);
        $this->assertSame('posted', $tx->status);
        $this->assertSame('250.0000', $this->net($bank));

        $this->post('/finance/transactions', [
            'type' => 'adjustment', 'occurred_on' => '2026-03-31', 'description' => 'Tidak seimbang',
            'lines' => [['account_id' => $bank, 'debit' => '250'], ['account_id' => $this->acc($h->id, '4900'), 'credit' => '200']],
        ])->assertSessionHasErrors('lines');
    }

    public function test_antrean_offline_json_dengan_idempotency_key_tidak_membuat_transaksi_ganda(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $payload = ['type' => 'expense', 'occurred_on' => '2026-03-05', 'description' => 'Parkir', 'amount' => '5000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5200'), 'post' => '1'];
        $headers = ['Idempotency-Key' => 'offline-uuid-1', 'X-Household-Id' => $h->id, 'Accept' => 'application/json'];

        $first = $this->actingAs($user)->postJson('/finance/transactions', $payload, $headers);
        $second = $this->postJson('/finance/transactions', $payload, $headers);

        $first->assertCreated()->assertJsonPath('replayed', false)->assertJsonPath('data.status', 'posted');
        $second->assertOk()->assertJsonPath('replayed', true)->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Transaction::query()->where('household_id', $h->id)->count());
        $this->assertSame('-5000.0000', $this->net($bank));
    }

    public function test_formulir_memuat_dukungan_offline_untuk_mode_sederhana(): void
    {
        [$user] = $this->ownerWithHousehold();

        $this->actingAs($user)->get('/finance/transactions/create')->assertOk()
            ->assertSee('hhOffline.queue', false)->assertSee('navigator.onLine', false)->assertSee('idempotency_key', false);
    }

    public function test_filter_pencarian_dan_paginasi_daftar_transaksi(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $member = World::member($h, $user, 'member', 'Siti');
        $this->expense($h->id, $user, $bank, '10000', '2026-03-01', '5100', World::personId($member));
        $this->expense($h->id, $user, $bank, '20000', '2026-03-02', '5200');
        $this->postedTx($h->id, $user, ['type' => 'expense', 'amount' => '30000', 'occurred_on' => '2026-04-01', 'description' => 'Bensin April', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5200')]);

        $this->actingAs($user);
        $this->get('/finance/transactions?q=bensin')->assertOk()->assertSee('Bensin April')->assertDontSee('Belanja');
        $this->get('/finance/transactions?from=2026-03-01&to=2026-03-31')->assertOk()->assertDontSee('Bensin April');
        $this->get('/finance/transactions?category_id='.$this->acc($h->id, '5200'))->assertOk()->assertSee('Bensin April');
        $this->get('/finance/transactions?person_id='.World::personId($member))->assertOk()->assertSee('Belanja')->assertDontSee('Bensin April');
        $this->get('/finance/transactions?account_id='.$bank.'&status=posted&type=expense')->assertOk()->assertSee('Bensin April');
        $this->get('/finance/transactions?status=voided')->assertOk()->assertSee('Belum ada transaksi yang cocok');
        $this->get('/finance/transactions?q=%25_%5C')->assertOk(); // wildcard LIKE dinetralkan
        $this->get('/finance/transactions?status=hack')->assertSessionHasErrors('status');
    }

    public function test_tampilan_laporan_harian_mingguan_bulanan_tahunan_kustom(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $this->income($h->id, $user, $this->bank($h->id, $user), '1000', '2026-03-05');
        $this->actingAs($user);

        foreach (['daily', 'weekly', 'monthly', 'yearly'] as $view) {
            $this->get("/finance/reports/income-statement?view={$view}&date=2026-03-05")->assertOk()->assertSee('Rp 1.000');
        }
        $this->get('/finance/reports/income-statement?view=custom&from=2026-03-01&to=2026-03-31')->assertOk()->assertSee('Rp 1.000');
        $this->get('/finance/reports/income-statement?view=daily&date=2026-03-06')->assertOk()->assertDontSee('Rp 1.000');
        $this->get('/finance/reports/income-statement?view=custom&from=2026-04-01&to=2026-03-01')->assertSessionHasErrors();
        $this->get('/finance/reports/income-statement?view=ngawur')->assertSessionHasErrors('view');
    }

    public function test_coa_tree_inline_edit_dan_menu_hanya_untuk_pengelola(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $member = World::member($h, $owner, 'member');

        $this->actingAs($owner)->get('/finance/accounts')->assertOk()->assertSee('Ubah')->assertSee('Tambah akun')->assertSee('1510 Elektronik');
        $this->put('/finance/accounts/'.$this->acc($h->id, '5100'), ['name' => 'Makan & Minum'])->assertRedirect();
        $this->assertSame('Makan & Minum', DB::table('accounts')->where('id', $this->acc($h->id, '5100'))->value('name'));

        app('auth')->forgetGuards();
        $this->actingAs($member)->get('/finance/accounts')->assertOk()->assertDontSee('Tambah akun');
        $this->put('/finance/accounts/'.$this->acc($h->id, '5100'), ['name' => 'Diretas'])->assertForbidden();
        $this->post('/finance/accounts', ['code' => '9100', 'name' => 'X', 'type' => 'asset'])->assertForbidden();
    }

    public function test_periode_hanya_ditutup_oleh_admin_dan_posting_web_ditolak(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $member = World::member($h, $owner, 'member');
        $bank = $this->bank($h->id, $owner);

        $this->actingAs($owner)->post('/finance/periods', ['name' => 'Maret', 'start_date' => '2026-03-01', 'end_date' => '2026-03-31'])->assertRedirect();
        $periodId = DB::table('accounting_periods')->value('id');
        $this->post("/finance/periods/{$periodId}/close")->assertRedirect();

        app('auth')->forgetGuards();
        $this->actingAs($member)->post("/finance/periods/{$periodId}/reopen")->assertForbidden();
        $this->post('/finance/transactions', [
            'type' => 'income', 'occurred_on' => '2026-03-10', 'description' => 'Telat', 'amount' => '10',
            'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100'), 'post' => '1',
        ])->assertSessionHasErrors('occurred_on');
        $this->assertSame(0, Transaction::query()->where('household_id', $h->id)->count(), 'tidak ada draf yatim setelah posting gagal');
    }

    // ---------------------------------------------------------------- keamanan

    public function test_anak_dan_eksternal_ditolak_di_semua_halaman_dan_aksi_keuangan(): void
    {
        [$owner, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $owner);
        $posted = $this->income($h->id, $owner, $bank, '100');
        $draft = $this->draftTx($h->id, $owner, ['type' => 'income', 'amount' => '1', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')]);

        foreach (['child', 'external'] as $role) {
            $user = World::member($h, $owner, $role);
            $this->actingAs($user);
            foreach (['/finance', '/finance/transactions', "/finance/transactions/{$posted->transactionId}", '/finance/accounts', '/finance/reports/balance-sheet', '/finance/periods', '/finance/import', '/finance/budgets'] as $url) {
                $this->get($url)->assertForbidden();
            }
            $this->post('/finance/transactions', ['type' => 'income', 'occurred_on' => '2026-03-01', 'description' => 'x', 'amount' => '1', 'to_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '4100')])->assertForbidden();
            $this->post("/finance/transactions/{$draft->id}/post")->assertForbidden();
            $this->post("/finance/transactions/{$posted->transactionId}/void", ['reason' => 'x'])->assertForbidden();
            $this->delete("/finance/transactions/{$draft->id}")->assertForbidden();
            $this->get('/')->assertOk()->assertDontSee('Keuangan bulan ini');
            app('auth')->forgetGuards();
        }
        $this->assertSame('draft', Transaction::query()->findOrFail($draft->id)->status);
    }

    public function test_pengguna_rumah_tangga_lain_tidak_dapat_membaca_atau_mengubah_data_yang_bukan_miliknya_idor(): void
    {
        [$ownerA, $hA] = $this->ownerWithHousehold('Pemilik A');
        [$ownerB, $hB] = $this->ownerWithHousehold('Pemilik B');
        $bankA = $this->bank($hA->id, $ownerA);
        $posted = $this->income($hA->id, $ownerA, $bankA, '100');
        $draft = $this->draftTx($hA->id, $ownerA, ['type' => 'income', 'amount' => '1', 'to_account_id' => $bankA, 'category_account_id' => $this->acc($hA->id, '4100')]);
        $periodId = (string) Str::uuid7();
        $this->actingAs($ownerB);

        // ID milik rumah tangga A diakses dalam konteks rumah tangga B → 404 (bukan bocor).
        $this->get("/finance/transactions/{$posted->transactionId}")->assertNotFound();
        $this->get("/finance/transactions/{$draft->id}/edit")->assertNotFound();
        $this->get("/finance/accounts/{$bankA}")->assertNotFound();
        $this->get("/finance/reports/ledger/{$bankA}?format=csv")->assertSessionHasErrors();
        $this->put("/finance/accounts/{$bankA}", ['name' => 'Dicuri'])->assertSessionHasErrors();
        $this->post("/finance/transactions/{$draft->id}/post")->assertSessionHasErrors();
        $this->post("/finance/transactions/{$posted->transactionId}/void", ['reason' => 'x'])->assertNotFound();
        $this->delete("/finance/transactions/{$draft->id}")->assertSessionHasErrors();
        $this->post("/finance/periods/{$periodId}/close")->assertSessionHasErrors();

        // Memakai akun A pada transaksi B ditolak.
        $this->post('/finance/transactions', ['type' => 'income', 'occurred_on' => '2026-03-01', 'description' => 'x', 'amount' => '1', 'to_account_id' => $bankA, 'category_account_id' => $this->acc($hB->id, '4100')])->assertSessionHasErrors();

        // Header X-Household-Id ke rumah tangga yang bukan keanggotaannya → 403.
        $this->getJson('/finance/transactions', ['X-Household-Id' => $hA->id])->assertForbidden();

        $this->assertSame('draft', Transaction::query()->findOrFail($draft->id)->status);
        $this->assertSame('posted', Transaction::query()->findOrFail($posted->transactionId)->status);
        $this->assertSame('Bank BCA', DB::table('accounts')->where('id', $bankA)->value('name'));
    }

    public function test_lampiran_valid_diunduh_lewat_controller_dengan_jejak_akses_dan_tidak_publik(): void
    {
        Storage::fake((string) config('filesystems.default'));
        [$owner, $h] = $this->ownerWithHousehold();
        $posted = $this->income($h->id, $owner, $this->bank($h->id, $owner), '100');
        $this->actingAs($owner);

        $this->post("/finance/transactions/{$posted->transactionId}/attachments", ['file' => UploadedFile::fake()->image('struk.png', 100, 100)])->assertRedirect();
        $pdf = UploadedFile::fake()->createWithContent('nota.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $this->post("/finance/transactions/{$posted->transactionId}/attachments", ['file' => $pdf])->assertRedirect();

        $attachment = TransactionAttachment::query()->where('transaction_id', $posted->transactionId)->where('mime_type', 'image/png')->firstOrFail();
        $this->assertSame(64, strlen($attachment->sha256));
        $this->assertStringNotContainsString('struk', $attachment->path, 'nama berkas di penyimpanan harus acak');
        $this->assertTrue(Storage::disk($attachment->disk)->exists($attachment->path));
        $this->assertSame(2, TransactionAttachment::query()->where('transaction_id', $posted->transactionId)->count());

        $response = $this->get("/finance/transactions/{$posted->transactionId}/attachments/{$attachment->id}");
        $response->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertDatabaseHas('file_access_logs', ['file_type' => 'finance_attachment', 'file_id' => $attachment->id, 'action' => 'download', 'household_id' => $h->id]);

        // lampiran pada transaksi posted tidak dapat dihapus
        $this->delete("/finance/transactions/{$posted->transactionId}/attachments/{$attachment->id}")->assertSessionHasErrors();
    }

    public function test_lampiran_tidak_valid_ditolak(): void
    {
        Storage::fake((string) config('filesystems.default'));
        [$owner, $h] = $this->ownerWithHousehold();
        $draft = $this->draftTx($h->id, $owner, ['type' => 'income', 'amount' => '1', 'to_account_id' => $this->bank($h->id, $owner), 'category_account_id' => $this->acc($h->id, '4100')]);
        $this->actingAs($owner);

        foreach ([
            'php menyamar png' => UploadedFile::fake()->createWithContent('struk.png', '<?php system($_GET["c"]); ?>'),
            'exe' => UploadedFile::fake()->createWithContent('virus.pdf', "MZ\x90\x00\x03\x00\x00\x00 program"),
            'html' => UploadedFile::fake()->createWithContent('x.jpg', '<html><script>alert(1)</script></html>'),
            'terlalu besar' => UploadedFile::fake()->create('besar.pdf', 6000, 'application/pdf'),
            'kosong' => UploadedFile::fake()->createWithContent('kosong.png', ''),
        ] as $label => $file) {
            $this->post("/finance/transactions/{$draft->id}/attachments", ['file' => $file])->assertSessionHasErrors();
            app('auth')->forgetGuards();
            $this->actingAs($owner);
        }
        $this->assertSame(0, TransactionAttachment::query()->count());
        $this->assertSame([], Storage::disk((string) config('filesystems.default'))->allFiles());
    }

    public function test_lampiran_idor_lintas_rumah_tangga_dan_peran_tanpa_izin(): void
    {
        Storage::fake((string) config('filesystems.default'));
        [$ownerA, $hA] = $this->ownerWithHousehold('Pemilik A');
        [$ownerB] = $this->ownerWithHousehold('Pemilik B');
        $child = World::member($hA, $ownerA, 'child');
        $posted = $this->income($hA->id, $ownerA, $this->bank($hA->id, $ownerA), '100');
        $this->actingAs($ownerA)->post("/finance/transactions/{$posted->transactionId}/attachments", ['file' => UploadedFile::fake()->image('a.png')])->assertRedirect();
        $attachment = TransactionAttachment::query()->firstOrFail();
        $url = "/finance/transactions/{$posted->transactionId}/attachments/{$attachment->id}";

        app('auth')->forgetGuards();
        $this->actingAs($ownerB)->get($url)->assertNotFound();
        $this->post("/finance/transactions/{$posted->transactionId}/attachments", ['file' => UploadedFile::fake()->image('b.png')])->assertNotFound();
        app('auth')->forgetGuards();
        $this->actingAs($child)->get($url)->assertForbidden();
        $this->assertDatabaseMissing('file_access_logs', ['user_id' => $ownerB->id]);
    }

    public function test_batch_impor_dan_rekonsiliasi_lintas_rumah_tangga_tidak_dapat_diakses(): void
    {
        [$ownerA, $hA] = $this->ownerWithHousehold('Pemilik A');
        [$ownerB] = $this->ownerWithHousehold('Pemilik B');
        $bankA = $this->bank($hA->id, $ownerA);
        $batch = app(ImportService::class)->upload($hA->id, $ownerA->id, UploadedFile::fake()->createWithContent('a.csv', "Tanggal,Jumlah\n2026-03-01,100"));
        $rec = app(ReconciliationService::class)->start($hA->id, $ownerA->id, $bankA, '2026-03-31', '0');

        $this->actingAs($ownerB);
        $this->get("/finance/import/{$batch->id}")->assertNotFound();
        $this->post("/finance/import/{$batch->id}/commit")->assertSessionHasErrors();
        $this->post("/finance/import/{$batch->id}/rollback")->assertSessionHasErrors();
        $this->get("/finance/import/{$batch->id}/errors")->assertNotFound();
        $this->get("/finance/reconciliations/{$rec->id}")->assertNotFound();
        $this->post("/finance/reconciliations/{$rec->id}/complete")->assertSessionHasErrors();
    }

    public function test_id_bukan_uuid_pada_url_menghasilkan_404_bukan_error_server(): void
    {
        [$user] = $this->ownerWithHousehold();
        $this->actingAs($user);

        foreach (['/finance/transactions/123', '/finance/accounts/abc', '/finance/import/xyz', '/finance/reconciliations/1', '/finance/transactions/%27%20OR%201=1--'] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_xss_pada_deskripsi_di_escape_di_halaman(): void
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $payload = '<script>alert("xss")</script>';
        $this->postedTx($h->id, $user, ['type' => 'expense', 'amount' => '10', 'description' => $payload, 'occurred_on' => now()->format('Y-m-d'), 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100')]);
        $this->actingAs($user);

        $this->get('/finance/transactions')->assertOk()->assertDontSee($payload, false)->assertSee('&lt;script&gt;', false);
    }
}
