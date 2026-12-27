<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Modules\Accounting\Data\PostedJournal;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Shared\Support\Spreadsheet\TabularImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\FinanceFixtures;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class ExportTest extends FeatureTestCase
{
    use FinanceFixtures;

    /** @return array{0: User, 1: Household, 2: string, 3: PostedJournal} */
    private function scenario(): array
    {
        [$user, $h] = $this->ownerWithHousehold();
        $bank = $this->bank($h->id, $user);
        $salary = $this->income($h->id, $user, $bank, '5000000', '2026-03-01');
        $this->expense($h->id, $user, $bank, '750000', '2026-03-04');

        return [$user, $h, $bank, $salary];
    }

    /** @return array{headers: list<string>, rows: list<array<string, string>>} */
    private function read($response, string $ext): array
    {
        return TabularImport::read($response->baseResponse->getFile()->getPathname(), $ext);
    }

    public function test_ekspor_jurnal_xlsx_memuat_id_transaksi_dan_jalur_hirarki_akun(): void
    {
        [$user, $h, , $salary] = $this->scenario();

        $response = $this->actingAs($user)->get('/finance/reports/journal?format=xlsx&view=custom&from=2026-03-01&to=2026-03-31');
        $response->assertOk();
        $table = $this->read($response, 'xlsx');

        $this->assertContains('ID Transaksi', $table['headers']);
        $this->assertContains('Jalur Akun', $table['headers']);
        $this->assertCount(4, $table['rows']);
        $first = $table['rows'][0];
        $this->assertSame($salary->transactionId, $first['ID Transaksi']);
        $this->assertSame($salary->journalEntryId, $first['ID Jurnal']);
        $this->assertSame('1000 Aset > 1200 Rekening Bank > 1210 Bank BCA', $first['Jalur Akun']);
        $this->assertSame('5000000.0000', $first['Debit']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'finance.export', 'household_id' => $h->id]);
    }

    public function test_ekspor_buku_besar_csv_dengan_saldo(): void
    {
        [$user, , $bank] = $this->scenario();

        $response = $this->actingAs($user)->get("/finance/reports/ledger/{$bank}?format=csv&from=2026-03-01&to=2026-03-31");
        $table = $this->read($response, 'csv');

        $this->assertSame('Saldo awal', $table['rows'][0]['Deskripsi']);
        $this->assertSame('Saldo akhir', end($table['rows'])['Deskripsi']);
        $this->assertSame('4250000.0000', end($table['rows'])['Saldo']);
        $this->assertCount(4, $table['rows']);
        $this->assertNotSame('', $table['rows'][1]['ID Transaksi']);
    }

    public function test_ekspor_neraca_laba_rugi_dan_arus_kas(): void
    {
        [$user] = $this->scenario();

        $bs = $this->read($this->actingAs($user)->get('/finance/reports/balance-sheet?format=xlsx&as_of=2026-03-31'), 'xlsx');
        $codes = array_column($bs['rows'], 'Kode');
        $this->assertContains('1210', $codes);
        $row = collect($bs['rows'])->firstWhere('Kode', '1000');
        $this->assertSame('4250000.0000', $row['Total (termasuk sub-akun)']);
        $this->assertSame('0', $row['Level']);
        $this->assertSame('2', collect($bs['rows'])->firstWhere('Kode', '1210')['Level']);

        $is = $this->read($this->actingAs($user)->get('/finance/reports/income-statement?format=csv&view=monthly&date=2026-03-10'), 'csv');
        $this->assertSame('5000000.0000', collect($is['rows'])->firstWhere('Akun', 'Total Pendapatan')['Total (termasuk sub-akun)']);
        $this->assertSame('4250000.0000', collect($is['rows'])->firstWhere('Akun', 'Laba/Rugi Bersih')['Total (termasuk sub-akun)']);

        $cf = $this->read($this->actingAs($user)->get('/finance/reports/cash-flow?format=xlsx&view=monthly&date=2026-03-10'), 'xlsx');
        $this->assertSame('4250000.0000', collect($cf['rows'])->firstWhere('Kelompok', 'Arus kas bersih')['Jumlah']);
    }

    public function test_ekspor_pdf_neraca_dan_laba_rugi(): void
    {
        [$user] = $this->scenario();

        foreach (['/finance/reports/balance-sheet?format=pdf&as_of=2026-03-31', '/finance/reports/income-statement?format=pdf&view=monthly&date=2026-03-10'] as $url) {
            $response = $this->actingAs($user)->get($url);
            $response->assertOk();
            $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }
    }

    public function test_semua_ekspor_keuangan_tidak_boleh_disimpan_cache_bersama(): void
    {
        [$user] = $this->scenario();

        foreach (['xlsx', 'csv', 'pdf'] as $format) {
            $response = $this->actingAs($user)->get("/finance/reports/balance-sheet?format={$format}&as_of=2026-03-31")->assertOk();
            $cache = (string) $response->headers->get('Cache-Control');
            $this->assertStringContainsString('private', $cache, $format);
            $this->assertStringContainsString('no-store', $cache, $format);
            $this->assertStringNotContainsString('public', $cache, $format);
        }
    }

    public function test_pdf_tidak_tersedia_untuk_arus_kas_dan_format_asing_ditolak(): void
    {
        [$user] = $this->scenario();

        $this->actingAs($user)->get('/finance/reports/cash-flow?format=pdf')->assertSessionHasErrors('format');
        $this->actingAs($user)->get('/finance/reports/balance-sheet?format=exe')->assertSessionHasErrors('format');
    }

    public function test_nilai_berawalan_rumus_di_ekspor_dinetralkan(): void
    {
        [$user, $h, $bank] = $this->scenario();
        $this->postedTx($h->id, $user, ['type' => 'expense', 'amount' => '10', 'occurred_on' => '2026-03-08', 'description' => '=HYPERLINK("http://jahat.test","klik")', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h->id, '5100')]);

        $table = $this->read($this->actingAs($user)->get('/finance/reports/journal?format=csv&view=custom&from=2026-03-08&to=2026-03-08'), 'csv');

        $this->assertStringStartsWith("'=HYPERLINK", $table['rows'][0]['Deskripsi']);
    }

    public function test_ekspor_dan_impor_bagan_akun_roundtrip(): void
    {
        [$user, $h] = $this->scenario();
        $response = $this->actingAs($user)->get('/finance/accounts/export?format=csv');
        $table = $this->read($response, 'csv');
        $this->assertContains('1210', array_column($table['rows'], 'Kode'));
        $this->assertSame('1200', collect($table['rows'])->firstWhere('Kode', '1210')['Kode Induk']);

        [$otherUser, $other] = $this->ownerWithHousehold('Rumah Lain');
        DB::table('accounts')->where('household_id', $other->id)->where('code', '1100')->update(['name' => 'Kas Rumah Lain']);
        $csv = "Kode,Nama,Tipe,Kode Induk,Dapat Diposting,Kas/Bank,Kontra\n1250,Reksa Dana,asset,1600,ya,tidak,tidak\n1600,Investasi,asset,1000,ya,tidak,tidak\n9000,Rusak,xxx,,ya,tidak,tidak\n";
        $upload = UploadedFile::fake()->createWithContent('coa.csv', $csv);

        $this->actingAs($otherUser)->post('/finance/accounts/import', ['file' => $upload])->assertSessionHasErrors('import');

        $this->assertDatabaseHas('accounts', ['household_id' => $other->id, 'code' => '1250']);
        $this->assertDatabaseMissing('accounts', ['household_id' => $other->id, 'code' => '9000']);
        $this->assertDatabaseMissing('accounts', ['household_id' => $h->id, 'code' => '1250']);
    }

    public function test_anak_dan_non_anggota_tidak_dapat_mengekspor(): void
    {
        [$owner, $h] = $this->scenario();
        $child = World::member($h, $owner, 'child');
        $stranger = World::user('Orang Asing');

        foreach (['/finance/reports/journal?format=xlsx', '/finance/reports/balance-sheet?format=pdf', '/finance/accounts/export?format=csv'] as $url) {
            $this->actingAs($child)->get($url)->assertForbidden();
            app('auth')->forgetGuards();
            $this->actingAs($stranger)->get($url)->assertRedirect(); // tanpa rumah tangga → diarahkan membuat rumah tangga
            app('auth')->forgetGuards();
        }
    }
}
