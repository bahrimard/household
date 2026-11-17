<?php

declare(strict_types=1);

namespace Tests\Feature\Reference;

use App\Modules\Reference\Contracts\RegionDirectory;
use App\Modules\Reference\Data\RegionView;
use Illuminate\Support\Facades\DB;
use Tests\FeatureTestCase;
use Tests\Support\RegionFixture;

final class RegionDirectoryTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RegionFixture::load();
    }

    private function dir(): RegionDirectory
    {
        return app(RegionDirectory::class);
    }

    /** @param  list<RegionView>  $views @return list<string> */
    private function codes(array $views): array
    {
        return array_map(fn ($v) => $v->code, $views);
    }

    public function test_provinsi_dan_anak_langsung_urut_benar(): void
    {
        $this->assertSame(['11', '31', '32'], $this->codes($this->dir()->provinces()));
        // Anak diurut nama: kabupaten "Kabupaten Bandung" mendahului "Kota Bandung".
        $this->assertSame(['32.04', '32.73'], $this->codes($this->dir()->children('32')));
        $this->assertSame(['32.73.01.1001', '32.73.01.1002'], $this->codes($this->dir()->children('32.73.01')));
        $this->assertSame([], $this->dir()->children('32.73.01.1001'), 'kelurahan tidak punya anak');
        $this->assertSame([], $this->dir()->children('99'));
        $this->assertSame([], $this->dir()->children("32' OR '1'='1"), 'masukan tak sah tidak menyentuh database');
    }

    public function test_find_dan_path_membentuk_label_alamat(): void
    {
        $leaf = $this->dir()->find('32.73.01.1002');
        $this->assertSame('Isola', $leaf?->name);
        $this->assertSame('kelurahan', $leaf?->kind);
        $this->assertNull($this->dir()->find('32.73.01.9999'));
        $this->assertNull($this->dir()->find('bukan-kode'));

        $path = $this->dir()->path('32.73.01.1002');
        $this->assertSame('Isola, Sukasari, Kota Bandung, Jawa Barat', $path?->label());
        $this->assertSame('Jawa Barat', $path?->nameAt(1));
        $this->assertSame('Kota Bandung', $path?->nameAt(2));
        $this->assertSame('32.73.01', $path?->codeAt(3));
        $this->assertSame('Isola', $path?->leaf()?->name);
        $this->assertNull($this->dir()->path('32.73.01.9999'));
    }

    public function test_pencarian_nama_awalan_didahulukan_dan_dapat_disaring(): void
    {
        $names = fn (array $v) => array_map(fn ($r) => $r->code, $v);

        // "bandung": cocok pada dua kabupaten/kota; urutan: awalan nama dulu (tidak ada: keduanya "mengandung").
        $this->assertSame(['32.04', '32.73'], $names($this->dir()->search('bandung')));
        $this->assertSame(['32.04', '32.73'], $names($this->dir()->search('BANDUNG', level: 2, underCode: '32')), 'tak peka huruf besar/kecil');
        $this->assertSame([], $names($this->dir()->search('bandung', underCode: '32.73')), 'induk sendiri bukan bagian subpohonnya');
        $this->assertSame(['32.73.01.1001'], $names($this->dir()->search('gegerkalong')));
        $this->assertSame(['31.71.01', '31.71.01.1001'], $names($this->dir()->search('gambir')), 'kecamatan sebelum kelurahan (tingkat lebih tinggi dulu)');
        $this->assertSame(['31.71.01.1001'], $names($this->dir()->search('gambir', level: 4)));
        $this->assertSame([], $names($this->dir()->search('gambir', underCode: '32')), 'dibatasi subpohon');
        $this->assertSame(['31.71.01', '31.71.01.1001'], $names($this->dir()->search('gambir', underCode: '31.71')));
    }

    public function test_pencarian_menolak_masukan_pendek_atau_tak_sah_dan_meloloskan_karakter_like(): void
    {
        $this->assertSame([], $this->dir()->search(''));
        $this->assertSame([], $this->dir()->search('a'), 'minimal dua karakter');
        $this->assertSame([], $this->dir()->search('  b '), 'spasi tidak dihitung');
        $this->assertSame([], $this->dir()->search('gambir', underCode: 'xx'));
        $this->assertSame([], $this->dir()->search('gambir', underCode: "31' OR 1=1 --"));

        // % dan _ diperlakukan harfiah, bukan wildcard.
        $this->assertSame([], $this->dir()->search('%%'));
        $this->assertSame([], $this->dir()->search('__'));
        $this->assertSame(['11.71'], $this->codes($this->dir()->search('100%')));
        $this->assertSame(['11.71'], $this->codes($this->dir()->search('uji_x')));
        $this->assertSame([], $this->dir()->search('ujiax'), '_ bukan wildcard satu karakter');

        $this->assertCount(1, $this->dir()->search('kota', limit: 1));
        $this->assertLessThanOrEqual(50, count($this->dir()->search('a1', limit: 1000)));
    }

    public function test_cari_persis_menurut_nama_untuk_migrasi_teks_lama(): void
    {
        $this->assertSame(['32'], $this->codes($this->dir()->findByName('jawa barat')));
        $this->assertSame(['32.73'], $this->codes($this->dir()->findByName(' Kota Bandung ', 2, '32')));
        $this->assertSame([], $this->dir()->findByName('Bandung'), 'harus persis, tanpa awalan Kota/Kabupaten');
        $this->assertSame([], $this->dir()->findByName('Kota Bandung', 2, '31'));
        $this->assertSame(['31.71.01', '31.71.01.1001'], $this->codes($this->dir()->findByName('Gambir')));
        $this->assertSame([], $this->dir()->findByName(''));
    }

    public function test_validasi_pilihan_bertingkat(): void
    {
        $d = $this->dir();

        $this->assertTrue($d->isValidSelection(null));
        $this->assertTrue($d->isValidSelection('32'));
        $this->assertTrue($d->isValidSelection('32', '32.73', '32.73.01', '32.73.01.1002'));

        $this->assertFalse($d->isValidSelection('32', '32.99'), 'kode tidak ada');
        $this->assertFalse($d->isValidSelection('31', '32.73'), 'bukan anak provinsi');
        $this->assertFalse($d->isValidSelection(null, '32.73'), 'celah tingkat');
        $this->assertFalse($d->isValidSelection('32', '32.73', '32.04.01'), 'kecamatan milik kabupaten lain');
        $this->assertFalse($d->isValidSelection('32', '32.73', '32.73.01', '32.04.01.2001'), 'kelurahan milik kecamatan lain');
        $this->assertFalse($d->isValidSelection('xx'));
    }

    public function test_satuan_nonaktif_tidak_ditawarkan_tetapi_tetap_terbaca_untuk_data_lama(): void
    {
        $this->assertSame(['32.73.01.1001', '32.73.01.1002'], $this->codes($this->dir()->children('32.73.01')));

        $rows = RegionFixture::ROWS;
        unset($rows['32.73.01.1002']);
        RegionFixture::load($rows); // force: snapshot menyusut kecil, tapi memang disengaja di tes

        $this->assertSame(['32.73.01.1001'], $this->codes($this->dir()->children('32.73.01')), 'cache dibuang setelah impor');
        $this->assertFalse($this->dir()->isValidSelection('32', '32.73', '32.73.01', '32.73.01.1002'), 'tidak boleh dipilih baru');
        $this->assertSame('Isola', $this->dir()->find('32.73.01.1002')?->name, 'data lama masih bisa dibaca');
        $this->assertFalse($this->dir()->find('32.73.01.1002')?->isActive);
        $this->assertNotNull($this->dir()->path('32.73.01.1002'));
        $this->assertSame([], $this->dir()->search('isola'));
    }

    public function test_cache_dipakai_dan_diperbarui_setelah_impor_baru(): void
    {
        $this->dir()->children('32.73.01'); // isi cache
        DB::enableQueryLog();
        $this->dir()->children('32.73.01');
        $this->assertCount(0, DB::getQueryLog(), 'panggilan kedua dilayani cache');

        $rows = RegionFixture::ROWS + ['32.73.01.1003' => 'Sukarasa'];
        RegionFixture::load($rows);

        $this->assertContains('32.73.01.1003', $this->codes($this->dir()->children('32.73.01')));
    }
}
