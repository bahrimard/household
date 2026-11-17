<?php

declare(strict_types=1);

namespace Tests\Unit\Reference;

use App\Modules\Reference\Domain\RegionCode;
use App\Modules\Reference\Domain\RegionKind;
use App\Modules\Reference\Domain\RegionSelection;
use App\Shared\Domain\DomainRuleViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegionCodeTest extends TestCase
{
    /** @return array<string, array{string, int, RegionKind, ?string}> */
    public static function valid(): array
    {
        return [
            'provinsi' => ['11', 1, RegionKind::Provinsi, null],
            'kabupaten' => ['32.04', 2, RegionKind::Kabupaten, '32'],
            'kabupaten batas 70' => ['32.70', 2, RegionKind::Kabupaten, '32'],
            'kota batas 71' => ['32.71', 2, RegionKind::Kota, '32'],
            'kota' => ['31.71', 2, RegionKind::Kota, '31'],
            'kecamatan' => ['31.71.01', 3, RegionKind::Kecamatan, '31.71'],
            'kelurahan (awalan 1)' => ['31.71.01.1001', 4, RegionKind::Kelurahan, '31.71.01'],
            'desa (awalan 2)' => ['32.04.01.2001', 4, RegionKind::Desa, '32.04.01'],
            'desa (awalan 3)' => ['91.01.01.3001', 4, RegionKind::Desa, '91.01.01'],
        ];
    }

    #[DataProvider('valid')]
    public function test_kode_sah_menurunkan_tingkat_jenis_dan_induk(string $raw, int $level, RegionKind $kind, ?string $parent): void
    {
        $code = RegionCode::of($raw);

        $this->assertSame($level, $code->level());
        $this->assertSame($kind, $code->kind());
        $this->assertSame($kind->level(), $level);
        $this->assertSame($parent, $code->parent()?->value);
    }

    /** @return array<string, array{string}> */
    public static function invalid(): array
    {
        return [
            'kosong' => [''],
            'satu digit' => ['1'],
            'tiga digit' => ['111'],
            'huruf' => ['AB'],
            'titik di ujung' => ['11.'],
            'segmen terlalu pendek' => ['11.1'],
            'tingkat empat terlalu pendek' => ['11.01.01.100'],
            'lima tingkat' => ['11.01.01.1001.01'],
            'spasi' => [' 11'],
            'injeksi' => ["11'; DROP TABLE ref_regions;--"],
        ];
    }

    #[DataProvider('invalid')]
    public function test_kode_tidak_sah_ditolak(string $raw): void
    {
        $this->assertFalse(RegionCode::isValid($raw));
        $this->expectException(DomainRuleViolation::class);
        RegionCode::of($raw);
    }

    public function test_lineage_dan_turunan(): void
    {
        $code = RegionCode::of('32.73.01.1002');

        $this->assertSame(['32', '32.73', '32.73.01', '32.73.01.1002'], $code->lineage());
        $this->assertTrue($code->isDescendantOf(RegionCode::of('32.73')));
        $this->assertFalse(RegionCode::of('32.73')->isDescendantOf(RegionCode::of('32.73')), 'bukan turunan dirinya sendiri');
        $this->assertFalse(RegionCode::of('32.74.01')->isDescendantOf(RegionCode::of('32.73')));
        $this->assertFalse(RegionCode::of('32')->isDescendantOf(RegionCode::of('32.73')), 'induk bukan turunan anak');
    }

    public function test_pilihan_bertingkat_sah_dan_tidak_sah(): void
    {
        $this->assertTrue(RegionSelection::tryFrom(null)?->isEmpty());
        $this->assertTrue(RegionSelection::tryFrom('')?->isEmpty());
        $this->assertSame(['32'], RegionSelection::tryFrom('32')?->values());
        $this->assertSame(['32', '32.73', '32.73.01', '32.73.01.1002'], RegionSelection::tryFrom('32', '32.73', '32.73.01', '32.73.01.1002')?->values());

        $this->assertNull(RegionSelection::tryFrom(null, '32.73'), 'celah: kabupaten tanpa provinsi');
        $this->assertNull(RegionSelection::tryFrom('32', null, '32.73.01'), 'celah: kecamatan tanpa kabupaten');
        $this->assertNull(RegionSelection::tryFrom('31', '32.73'), 'kabupaten bukan anak provinsi');
        $this->assertNull(RegionSelection::tryFrom('32', '32.73', '32.04.01'), 'kecamatan bukan anak kabupaten');
        $this->assertNull(RegionSelection::tryFrom('32.73'), 'kode tingkat 2 di kolom provinsi');
        $this->assertNull(RegionSelection::tryFrom('xx'));
    }
}
