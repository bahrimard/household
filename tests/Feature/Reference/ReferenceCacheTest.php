<?php

declare(strict_types=1);

namespace Tests\Feature\Reference;

use App\Modules\Reference\Contracts\ReferenceLookup;
use App\Modules\Reference\Contracts\RegionDirectory;
use App\Modules\Reference\Data\CountryView;
use App\Modules\Reference\Data\RegionView;
use Illuminate\Support\Facades\Cache;
use Tests\FeatureTestCase;
use Tests\Support\RegionFixture;

/**
 * Regresi: tes lain memakai cache `array` yang tidak menserialisasi, sehingga objek di cache lolos.
 * Di produksi (redis) Laravel 13 menolak unserialize objek (`cache.serializable_classes = false`) dan
 * pembacaan kedua kembali sebagai __PHP_Incomplete_Class. Tes ini memakai store `file` yang menserialisasi.
 */
final class ReferenceCacheTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'file']);
        Cache::store('file')->flush();
    }

    protected function tearDown(): void
    {
        Cache::store('file')->flush();
        parent::tearDown();
    }

    public function test_data_acuan_dari_cache_yang_menserialisasi_tetap_berupa_dto_lengkap(): void
    {
        RegionFixture::load();
        $lookup = app(ReferenceLookup::class);
        $regions = app(RegionDirectory::class);

        // Panggilan pertama mengisi cache, kedua membaca dari cache terserialisasi.
        foreach ([1, 2] as $round) {
            $first = $lookup->countries()[0];
            $this->assertInstanceOf(CountryView::class, $first, "countries putaran $round");
            $this->assertSame('IDR', $lookup->currency('IDR')?->code, "currencies putaran $round");
            $this->assertTrue($lookup->timezoneExists('Asia/Jakarta'), "timezones putaran $round");
            $this->assertSame('Laki-laki', $lookup->valueLabel('gender', 'male'), "values putaran $round");
            $this->assertCount(2, $lookup->languages(supportedOnly: true), "languages putaran $round");

            $this->assertContainsOnlyInstancesOf(RegionView::class, $regions->provinces());
            $this->assertSame(['11', '31', '32'], array_map(fn (RegionView $r) => $r->code, $regions->provinces()), "provinsi putaran $round");
            $this->assertSame(['32.04', '32.73'], array_map(fn (RegionView $r) => $r->code, $regions->children('32')), "anak putaran $round");
        }
    }
}
