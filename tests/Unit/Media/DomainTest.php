<?php

declare(strict_types=1);

namespace Tests\Unit\Media;

use App\Modules\Media\Domain\ByteRange;
use App\Modules\Media\Domain\ExifSanitizer;
use App\Modules\Media\Domain\JpegExifStripper;
use App\Modules\Media\Domain\MediaTypePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DomainTest extends TestCase
{
    /** @return array<string, array{string, string, string|null}> */
    public static function typeCases(): array
    {
        return [
            'jpeg' => ['image/jpeg', 'jpg', 'photo'],
            'jpeg ekstensi besar' => ['image/jpeg', 'JPEG', 'photo'],
            'png' => ['image/png', 'png', 'photo'],
            'mp4' => ['video/mp4', 'mp4', 'video'],
            'mov' => ['video/quicktime', 'mov', 'video'],
            'mp3' => ['audio/mpeg', 'mp3', 'audio'],
            'pdf' => ['application/pdf', 'pdf', 'document'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx', 'document'],
            'jpeg isi tapi ekstensi png' => ['image/jpeg', 'png', null],
            'php berkedok jpg' => ['text/x-php', 'jpg', null],
            'html berkedok jpg' => ['text/html', 'jpg', null],
            'svg ditolak (XSS)' => ['image/svg+xml', 'svg', null],
            'exe' => ['application/x-dosexec', 'exe', null],
            'zip berkedok docx' => ['application/zip', 'docx', null],
            'js' => ['application/javascript', 'js', null],
            'tanpa ekstensi' => ['image/png', '', null],
        ];
    }

    #[DataProvider('typeCases')]
    public function test_klasifikasi_jenis_berdasarkan_mime_dan_ekstensi(string $mime, string $ext, ?string $expected): void
    {
        $this->assertSame($expected, MediaTypePolicy::classify($mime, $ext));
    }

    public function test_hanya_mime_aman_yang_boleh_inline(): void
    {
        $this->assertTrue(MediaTypePolicy::isInlineSafe('image/png'));
        $this->assertTrue(MediaTypePolicy::isInlineSafe('video/mp4'));
        $this->assertTrue(MediaTypePolicy::isInlineSafe('application/pdf'));
        $this->assertFalse(MediaTypePolicy::isInlineSafe('text/plain'));
        $this->assertFalse(MediaTypePolicy::isInlineSafe('text/html'));
        $this->assertFalse(MediaTypePolicy::isInlineSafe('application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
    }

    public function test_daftar_putih_tidak_memuat_tipe_berbahaya(): void
    {
        foreach (['text/html', 'image/svg+xml', 'application/x-httpd-php', 'application/javascript', 'application/x-msdownload', 'text/x-php'] as $bad) {
            $this->assertNotContains($bad, MediaTypePolicy::allowedMimes());
        }
    }

    public function test_range_awal_akhir_dan_terbuka(): void
    {
        $r = ByteRange::parse('bytes=0-99', 1000);
        $this->assertInstanceOf(ByteRange::class, $r);
        $this->assertSame([0, 99, 100], [$r->start, $r->end, $r->length()]);

        $open = ByteRange::parse('bytes=900-', 1000);
        $this->assertSame([900, 999], [$open->start, $open->end]);

        $clamped = ByteRange::parse('bytes=500-99999', 1000);
        $this->assertSame(999, $clamped->end);
    }

    public function test_range_suffix(): void
    {
        $r = ByteRange::parse('bytes=-100', 1000);
        $this->assertSame([900, 999], [$r->start, $r->end]);
        $this->assertSame(0, ByteRange::parse('bytes=-5000', 1000)->start);
    }

    public function test_range_tidak_dapat_dipenuhi_atau_diabaikan(): void
    {
        $this->assertFalse(ByteRange::parse('bytes=1000-2000', 1000));
        $this->assertFalse(ByteRange::parse('bytes=500-100', 1000));
        $this->assertFalse(ByteRange::parse('bytes=-0', 1000));
        $this->assertFalse(ByteRange::parse('bytes=0-10', 0));

        $this->assertNull(ByteRange::parse(null, 1000));
        $this->assertNull(ByteRange::parse('', 1000));
        $this->assertNull(ByteRange::parse('items=0-5', 1000));
        $this->assertNull(ByteRange::parse('bytes=abc', 1000));
        $this->assertNull(ByteRange::parse('bytes=0-5,10-20', 1000), 'multi-rentang: kirim penuh');
        $this->assertNull(ByteRange::parse('bytes=-', 1000));
    }

    private function jpegWithExif(): string
    {
        $payload = "Exif\0\0".'II*'."\0".str_repeat('G', 30);
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
        $app0 = "\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
        $icc = "\xFF\xE2\x00\x06ICC!";
        $scan = "\xFF\xDA\x00\x04\x00\x00IMAGEDATA\xFF\xD9";

        return "\xFF\xD8".$app0.$app1.$icc.$scan;
    }

    public function test_exif_dibuang_dan_segmen_lain_dipertahankan(): void
    {
        $original = $this->jpegWithExif();
        $stripped = JpegExifStripper::strip($original);

        $this->assertTrue(JpegExifStripper::hasExif($original));
        $this->assertFalse(JpegExifStripper::hasExif($stripped));
        $this->assertStringNotContainsString('Exif', $stripped);
        $this->assertStringNotContainsString('GGGG', $stripped);
        $this->assertStringContainsString('JFIF', $stripped);
        $this->assertStringContainsString('ICC!', $stripped);
        $this->assertStringEndsWith("IMAGEDATA\xFF\xD9", $stripped);
        $this->assertStringStartsWith("\xFF\xD8", $stripped);
    }

    public function test_stripper_tidak_merusak_berkas_non_jpeg_atau_rusak(): void
    {
        $this->assertSame('bukan jpeg', JpegExifStripper::strip('bukan jpeg'));
        $this->assertSame('', JpegExifStripper::strip(''));
        $broken = "\xFF\xD8\xFF\xE1\xFF\xFFpotong";
        $this->assertSame($broken, JpegExifStripper::strip($broken));
        $noExif = "\xFF\xD8\xFF\xE0\x00\x04ab\xFF\xDA\x00\x02xyz\xFF\xD9";
        $this->assertSame($noExif, JpegExifStripper::strip($noExif));
    }

    public function test_whitelist_exif_membuang_gps_dan_nilai_berbahaya(): void
    {
        $clean = ExifSanitizer::whitelist([
            'Make' => 'Canon', 'Model' => "EOS\x00 R5", 'DateTimeOriginal' => '2026:01:02 03:04:05',
            'GPSLatitude' => ['6/1', '0/1', '0/1'], 'GPSLongitude' => ['106/1', '0/1', '0/1'], 'UserComment' => 'rahasia',
            'MakerNote' => 'blob', 'ISOSpeedRatings' => 200, 'Software' => str_repeat('x', 500),
        ]);

        $this->assertSame(['Make', 'Model', 'DateTimeOriginal', 'ISOSpeedRatings', 'Software'], array_keys($clean));
        $this->assertSame('EOS R5', $clean['Model']);
        $this->assertSame(120, mb_strlen((string) $clean['Software']));
        $this->assertArrayNotHasKey('GPSLatitude', $clean);
    }

    public function test_gps_dikonversi_ke_desimal_dengan_tanda_belahan_bumi(): void
    {
        $jakarta = ExifSanitizer::gps(['GPSLatitude' => ['6/1', '12/1', '0/1'], 'GPSLatitudeRef' => 'S', 'GPSLongitude' => ['106/1', '48/1', '0/1'], 'GPSLongitudeRef' => 'E']);
        $this->assertEqualsWithDelta(-6.2, $jakarta['lat'], 0.0001);
        $this->assertEqualsWithDelta(106.8, $jakarta['lng'], 0.0001);

        $west = ExifSanitizer::gps(['GPSLatitude' => ['10/1', '0/1', '0/1'], 'GPSLatitudeRef' => 'N', 'GPSLongitude' => ['75/1', '30/1', '0/1'], 'GPSLongitudeRef' => 'W']);
        $this->assertEqualsWithDelta(-75.5, $west['lng'], 0.0001);
    }

    public function test_gps_tidak_valid_diabaikan(): void
    {
        $this->assertNull(ExifSanitizer::gps([]));
        $this->assertNull(ExifSanitizer::gps(['GPSLatitude' => ['x', 'y'], 'GPSLatitudeRef' => 'N', 'GPSLongitude' => ['1/1', '0/1', '0/1'], 'GPSLongitudeRef' => 'E']));
        $this->assertNull(ExifSanitizer::gps(['GPSLatitude' => ['100/1', '0/1', '0/1'], 'GPSLatitudeRef' => 'N', 'GPSLongitude' => ['1/1', '0/1', '0/1'], 'GPSLongitudeRef' => 'E']), 'lintang di luar rentang');
        $this->assertNull(ExifSanitizer::gps(['GPSLatitude' => ['1/0', '0/1', '0/1'], 'GPSLatitudeRef' => 'N', 'GPSLongitude' => ['1/1', '0/1', '0/1'], 'GPSLongitudeRef' => 'E']), 'pembagi nol');
    }
}
