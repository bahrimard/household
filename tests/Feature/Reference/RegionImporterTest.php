<?php

declare(strict_types=1);

namespace Tests\Feature\Reference;

use App\Modules\Reference\Application\RegionImporter;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FeatureTestCase;
use Tests\Support\RegionFixture;

final class RegionImporterTest extends FeatureTestCase
{
    private function importer(): RegionImporter
    {
        return app(RegionImporter::class);
    }

    /** @param  array<string, string>  $rows */
    private function import(array $rows, bool $force = false): array
    {
        $path = RegionFixture::csv($rows);
        try {
            return $this->importer()->import($path, force: $force);
        } finally {
            @unlink($path);
        }
    }

    public function test_impor_mengisi_hierarki_dengan_tingkat_jenis_dan_induk_benar(): void
    {
        $result = $this->import(RegionFixture::ROWS);

        $this->assertSame(count(RegionFixture::ROWS), $result['total']);
        $this->assertSame([1 => 3, 2 => 5, 3 => 3, 4 => 4], $result['levels']);
        $this->assertSame(0, $result['deactivated']);

        $row = DB::table('ref_regions')->where('code', '32.73.01.1002')->first();
        $this->assertSame('Isola', $row->name);
        $this->assertSame(4, (int) $row->level);
        $this->assertSame('kelurahan', $row->kind);
        $this->assertSame('32.73.01', $row->parent_code);
        $this->assertSame('desa', DB::table('ref_regions')->where('code', '32.04.01.2001')->value('kind'));
        $this->assertSame('kota', DB::table('ref_regions')->where('code', '32.73')->value('kind'));
        $this->assertSame('kabupaten', DB::table('ref_regions')->where('code', '32.04')->value('kind'));
        $this->assertNull(DB::table('ref_regions')->where('code', '32')->value('parent_code'));
    }

    public function test_impor_idempoten_id_tetap_dan_tidak_menggandakan(): void
    {
        $this->import(RegionFixture::ROWS);
        $before = DB::table('ref_regions')->pluck('id', 'code')->all();
        ksort($before);

        $second = $this->import(RegionFixture::ROWS);

        $after = DB::table('ref_regions')->pluck('id', 'code')->all();
        ksort($after);
        $this->assertSame($before, $after);
        $this->assertSame(count(RegionFixture::ROWS), DB::table('ref_regions')->count());
        $this->assertSame(0, $second['deactivated']);
    }

    public function test_nama_diperbarui_dan_satuan_yang_hilang_dinonaktifkan_bukan_dihapus(): void
    {
        $this->import(RegionFixture::ROWS);

        $next = RegionFixture::ROWS;
        $next['32.73'] = 'Kota Bandung Raya';
        unset($next['32.73.01.1002']); // Isola hilang dari snapshot baru
        $result = $this->import($next, force: true);

        $this->assertSame(1, $result['deactivated']);
        $this->assertSame('Kota Bandung Raya', DB::table('ref_regions')->where('code', '32.73')->value('name'));
        $isola = DB::table('ref_regions')->where('code', '32.73.01.1002')->first();
        $this->assertNotNull($isola, 'tidak dihapus: alamat lama tetap valid');
        $this->assertFalse((bool) $isola->is_active);
        $this->assertNotNull($isola->deactivated_at);

        // Muncul lagi pada snapshot berikutnya: aktif kembali.
        $this->import(RegionFixture::ROWS, force: true);
        $isola = DB::table('ref_regions')->where('code', '32.73.01.1002')->first();
        $this->assertTrue((bool) $isola->is_active);
        $this->assertNull($isola->deactivated_at);
    }

    public function test_snapshot_yang_menyusut_lebih_dari_sepuluh_persen_ditolak_tanpa_force(): void
    {
        $this->import(RegionFixture::ROWS);

        try {
            $this->import(['31' => 'Daerah Khusus Ibukota Jakarta']);
            $this->fail('seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('menyusut', $e->getMessage());
        }
        $this->assertSame(count(RegionFixture::ROWS), DB::table('ref_regions')->where('is_active', true)->count());
    }

    public function test_snapshot_cacat_ditolak_sebelum_database_disentuh(): void
    {
        $cases = [
            'induk tidak ada' => ['31.71' => 'Kota Administrasi Jakarta Pusat'],
            'kode tidak sah' => ['31' => 'DKI', '3.1' => 'x'],
            'nama kosong' => ['31' => ''],
            'nama terlalu panjang' => ['31' => str_repeat('a', 101)],
            'kosong' => [],
        ];

        foreach ($cases as $label => $rows) {
            try {
                $this->import($rows, force: true);
                $this->fail("seharusnya ditolak: $label");
            } catch (DomainRuleViolation) {
                $this->assertSame(0, DB::table('ref_regions')->count(), $label);
            }
        }
    }

    public function test_kode_ganda_dan_baris_rusak_pada_berkas_ditolak(): void
    {
        $dup = tempnam(sys_get_temp_dir(), 'dup_');
        file_put_contents($dup, "31,A\n31,B\n");
        $broken = tempnam(sys_get_temp_dir(), 'brk_');
        file_put_contents($broken, "31,A,ekstra\n");

        try {
            foreach ([$dup, $broken, '/tidak/ada.csv'] as $path) {
                try {
                    $this->importer()->import($path);
                    $this->fail("seharusnya ditolak: $path");
                } catch (DomainRuleViolation) {
                    $this->assertSame(0, DB::table('ref_regions')->count());
                }
            }
        } finally {
            @unlink($dup);
            @unlink($broken);
        }
    }

    public function test_berkas_gz_dan_nama_dengan_koma_serta_kutip_terbaca(): void
    {
        $plain = RegionFixture::csv(['31' => 'Jakarta, "Ibukota"', '31.71' => "Kota Ba'u"]);
        $gz = $plain.'.gz';
        file_put_contents($gz, gzencode((string) file_get_contents($plain)));

        try {
            $this->importer()->import($gz);
        } finally {
            @unlink($plain);
            @unlink($gz);
        }

        $this->assertSame('Jakarta, "Ibukota"', DB::table('ref_regions')->where('code', '31')->value('name'));
        $this->assertSame("Kota Ba'u", DB::table('ref_regions')->where('code', '31.71')->value('name'));
    }

    public function test_snapshot_resmi_yang_ikut_modul_diimpor_penuh_dan_idempoten(): void
    {
        $first = $this->importer()->import(RegionImporter::bundledPath());
        $this->assertSame(91599, $first['total']);
        $this->assertSame([1 => 38, 2 => 514, 3 => 7285, 4 => 83762], $first['levels']);
        $this->assertSame(91599, DB::table('ref_regions')->count());
        $this->assertSame(0, DB::table('ref_regions')->where('is_active', false)->count());

        $second = $this->importer()->import(RegionImporter::bundledPath());
        $this->assertSame(0, $second['deactivated']);
        $this->assertSame(91599, DB::table('ref_regions')->count());
        $this->assertSame(91599, (int) DB::table('ref_datasets')->where('key', 'regions')->value('row_count'));
    }

    public function test_perintah_artisan_mengimpor_dan_melaporkan_hasil(): void
    {
        $path = RegionFixture::csv();
        try {
            $this->artisan('reference:import-regions', ['--file' => $path])
                ->expectsOutputToContain('Wilayah diimpor: '.count(RegionFixture::ROWS))
                ->assertSuccessful();
            $this->artisan('reference:import-regions', ['--file' => '/tidak/ada.csv'])->assertFailed();
        } finally {
            @unlink($path);
        }
    }

    public function test_if_changed_melewati_impor_bila_berkas_sama_dan_mengimpor_bila_berubah(): void
    {
        $path = RegionFixture::csv();
        try {
            $this->artisan('reference:import-regions', ['--file' => $path, '--if-changed' => true])->expectsOutputToContain('Wilayah diimpor')->assertSuccessful();
            $this->artisan('reference:import-regions', ['--file' => $path, '--if-changed' => true])->expectsOutputToContain('tidak berubah')->assertSuccessful();

            file_put_contents($path, '"33","Jawa Tengah"'."\n", FILE_APPEND);
            $this->artisan('reference:import-regions', ['--file' => $path, '--if-changed' => true])->expectsOutputToContain('Wilayah diimpor')->assertSuccessful();
            $this->assertSame('Jawa Tengah', DB::table('ref_regions')->where('code', '33')->value('name'));

            // Tanpa --if-changed selalu mengimpor (operator memaksa).
            $this->artisan('reference:import-regions', ['--file' => $path])->expectsOutputToContain('Wilayah diimpor')->assertSuccessful();
        } finally {
            @unlink($path);
        }
    }

    /** @return array<string, array{string, ?string, int, string, string}> */
    public static function badRows(): array
    {
        return [
            'tingkat tidak sama dengan jumlah titik' => ['31.71', '31', 3, 'kota', 'x'],
            'induk salah' => ['31.71.01', '32.73', 3, 'kecamatan', 'x'],
            'jenis tidak cocok dengan tingkat' => ['31', null, 1, 'kota', 'x'],
            'kota dengan kode kabupaten' => ['31.05', '31', 2, 'kota', 'x'],
            'kabupaten dengan kode kota' => ['31.72', '31', 2, 'kabupaten', 'x'],
            'format kode salah' => ['3.1', null, 1, 'provinsi', 'x'],
            'nama kosong' => ['31', null, 1, 'provinsi', ' '],
        ];
    }

    #[DataProvider('badRows')]
    public function test_constraint_database_menolak_baris_yang_melanggar_aturan_hierarki(string $code, ?string $parent, int $level, string $kind, string $name): void
    {
        DB::table('ref_regions')->insert($this->row('32', null, 1, 'provinsi', 'Jabar'));
        DB::table('ref_regions')->insert($this->row('32.73', '32', 2, 'kota', 'Kota Bandung'));
        DB::table('ref_regions')->insert($this->row('31', null, 1, 'provinsi', 'DKI'));

        $this->expectException(QueryException::class);
        DB::table('ref_regions')->insert($this->row($code, $parent, $level, $kind, $name));
    }

    public function test_induk_tidak_bisa_dihapus_selama_masih_punya_anak(): void
    {
        $this->import(RegionFixture::ROWS);

        $this->expectException(QueryException::class);
        DB::table('ref_regions')->where('code', '32.73')->delete();
    }

    public function test_nonaktif_wajib_punya_waktu_penonaktifan(): void
    {
        DB::table('ref_regions')->insert($this->row('31', null, 1, 'provinsi', 'DKI'));

        $this->expectException(QueryException::class);
        DB::table('ref_regions')->where('code', '31')->update(['is_active' => false, 'deactivated_at' => null]);
    }

    /** @return array<string, mixed> */
    private function row(string $code, ?string $parent, int $level, string $kind, string $name): array
    {
        return [
            'id' => (string) Str::uuid7(), 'code' => $code, 'parent_code' => $parent, 'level' => $level,
            'kind' => $kind, 'name' => $name, 'is_active' => true, 'source' => 'tes',
            'created_at' => now(), 'updated_at' => now(),
        ];
    }
}
