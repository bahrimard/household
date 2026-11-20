<?php

declare(strict_types=1);

namespace Tests\Feature\Reference;

use App\Modules\Reference\Application\PostalCodeImporter;
use App\Modules\Reference\Contracts\PostalCodeDirectory;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FeatureTestCase;
use Tests\Support\PostalCodeFixture;
use Tests\Support\RegionFixture;

/** Data kode pos pada tes ini PALSU (lihat PostalCodeFixture). */
final class PostalCodeImporterTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RegionFixture::load();
    }

    /** @param  list<array{0: string, 1: string}>  $rows */
    private function import(array $rows, bool $force = false, bool $strict = false, bool $header = true): array
    {
        $path = PostalCodeFixture::csv($rows, $header);
        try {
            return app(PostalCodeImporter::class)->import($path, 'fixture-palsu', $force, $strict);
        } finally {
            @unlink($path);
        }
    }

    public function test_impor_menyimpan_pasangan_dan_melewati_kode_pos_kosong(): void
    {
        $r = $this->import(PostalCodeFixture::ROWS);

        $this->assertSame(['rows' => 3, 'villages' => 2, 'skipped_empty' => 1, 'unknown' => 0, 'removed' => 0], $r);
        $dir = app(PostalCodeDirectory::class);
        $this->assertSame(['99001'], $dir->forVillage('32.73.01.1002'));
        $this->assertSame(['99002', '99003'], $dir->forVillage('32.73.01.1001'), 'satu kelurahan, dua kode pos');
        $this->assertSame([], $dir->forVillage('31.71.01.1001'));
        $this->assertSame([], $dir->forVillage('32.73'), 'bukan tingkat kelurahan/desa');
        $this->assertSame([], $dir->forVillage('bukan-kode'));
    }

    public function test_impor_idempotent_dan_pasangan_yang_hilang_dihapus(): void
    {
        $this->import(PostalCodeFixture::ROWS);
        $again = $this->import(PostalCodeFixture::ROWS);
        $this->assertSame(0, $again['removed']);
        $this->assertSame(3, DB::table('ref_postal_codes')->count());

        $r = $this->import([['32.73.01.1001', '99002'], ['32.73.01.1002', '99001']], force: true);
        $this->assertSame(1, $r['removed']);
        $this->assertSame(['99002'], app(PostalCodeDirectory::class)->forVillage('32.73.01.1001'), 'cache diperbarui setelah impor');
    }

    public function test_baris_duplikat_dihitung_sekali_dan_berkas_tanpa_header_berfungsi(): void
    {
        $r = $this->import([['32.73.01.1002', '99001'], ['32.73.01.1002', '99001']], header: false);
        $this->assertSame(1, $r['rows']);
    }

    public function test_kode_wilayah_tak_dikenal_dilewati(): void
    {
        $r = $this->import([['32.73.01.1002', '99001'], ['32.73.01.9999', '99004']]);
        $this->assertSame(1, $r['unknown']);
        $this->assertSame(0, DB::table('ref_postal_codes')->where('postal_code', '99004')->count());
    }

    public function test_kode_wilayah_tak_dikenal_ditolak_saat_strict(): void
    {
        $this->expectException(DomainRuleViolation::class);
        $this->import([['32.73.01.1002', '99001'], ['32.73.01.9999', '99004']], strict: true);
    }

    /** @return array<string, array{list<array{0: string, 1: string}>}> */
    public static function badRows(): array
    {
        return [
            'kode pos 4 digit' => [[['32.73.01.1002', '9900']]],
            'kode pos huruf' => [[['32.73.01.1002', '99a01']]],
            'kode bukan tingkat desa' => [[['32.73', '99001']]],
            'kode rusak' => [[['abc', '99001']]],
        ];
    }

    /** @param  list<array{0: string, 1: string}>  $rows */
    #[DataProvider('badRows')]
    public function test_berkas_tidak_valid_ditolak_dan_database_tidak_tersentuh(array $rows): void
    {
        $this->import([['32.73.01.1002', '99001']]);

        try {
            $this->import($rows);
            $this->fail('Seharusnya ditolak.');
        } catch (DomainRuleViolation) {
            $this->assertSame(1, DB::table('ref_postal_codes')->count());
        }
    }

    public function test_berkas_menyusut_ditolak_tanpa_force(): void
    {
        $this->import(PostalCodeFixture::ROWS);

        $this->expectException(DomainRuleViolation::class);
        $this->expectExceptionMessage('menyusut');
        $this->import([['32.73.01.1002', '99001']]);
    }

    public function test_berkas_tanpa_baris_yang_cocok_ditolak(): void
    {
        $this->expectException(DomainRuleViolation::class);
        $this->import([['32.73.01.9999', '99004']], force: true);
    }

    public function test_constraint_database_menolak_kode_pos_tak_sah(): void
    {
        $this->expectException(QueryException::class);
        DB::table('ref_postal_codes')->insert([
            'id' => (string) Str::uuid7(), 'village_code' => '32.73.01.1002', 'postal_code' => 'ABCDE',
            'source' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_perintah_artisan_wajib_file_dan_mengimpor_berkas_lokal(): void
    {
        $this->artisan('reference:import-postal-codes')->assertFailed();

        $path = PostalCodeFixture::csv();
        try {
            $this->artisan('reference:import-postal-codes', ['--file' => $path, '--source' => 'fixture-palsu'])
                ->expectsOutputToContain('3 pasangan untuk 2 kelurahan/desa')->assertSuccessful();
            $this->artisan('reference:import-postal-codes', ['--file' => $path])->assertSuccessful();
        } finally {
            @unlink($path);
        }
        $this->assertSame(3, DB::table('ref_postal_codes')->count());
        $this->artisan('reference:import-postal-codes', ['--file' => '/tidak/ada.csv'])->assertFailed();
    }
}
