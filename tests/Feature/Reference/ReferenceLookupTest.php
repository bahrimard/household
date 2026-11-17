<?php

declare(strict_types=1);

namespace Tests\Feature\Reference;

use App\Modules\Reference\Application\ReferenceDataLoader;
use App\Modules\Reference\Contracts\ReferenceLookup;
use App\Modules\Reference\Infrastructure\ReferenceCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\FeatureTestCase;

final class ReferenceLookupTest extends FeatureTestCase
{
    private function lookup(): ReferenceLookup
    {
        return app(ReferenceLookup::class);
    }

    public function test_migrasi_memuat_data_acuan_kecil(): void
    {
        $this->assertCount(249, $this->lookup()->countries());
        $this->assertSame('Indonesia', $this->lookup()->country('id')?->nameId);
        $this->assertSame('IDR', $this->lookup()->country('ID')?->currencyCode);
        $this->assertNull($this->lookup()->country('ZZ'));

        $idr = $this->lookup()->currency('idr');
        $this->assertSame(2, $idr?->minorUnit);
        $this->assertSame('360', $idr?->numeric);
        $this->assertSame(0, $this->lookup()->currency('JPY')?->minorUnit);
        $this->assertNull($this->lookup()->currency('XYZ'));

        $this->assertTrue($this->lookup()->timezoneExists('Asia/Jakarta'));
        $this->assertTrue($this->lookup()->timezoneExists('UTC'));
        $this->assertFalse($this->lookup()->timezoneExists('Asia/Atlantis'));
        $this->assertFalse($this->lookup()->timezoneExists("Asia/Jakarta'; --"));

        $this->assertSame(['en', 'id'], collect($this->lookup()->languages(supportedOnly: true))->pluck('alpha2')->sort()->values()->all());
        $this->assertGreaterThan(150, count($this->lookup()->languages()));
    }

    public function test_mata_uang_dasar_tidak_menawarkan_dana_logam_atau_kode_khusus(): void
    {
        $codes = array_map(fn ($c) => $c->code, $this->lookup()->currencies());
        $all = array_map(fn ($c) => $c->code, $this->lookup()->currencies(onlyCurrencies: false));

        $this->assertContains('IDR', $codes);
        foreach (['XAU', 'XAG', 'XXX', 'XDR', 'CHE', 'USN'] as $notCurrency) {
            $this->assertNotContains($notCurrency, $codes);
            $this->assertContains($notCurrency, $all);
        }
    }

    public function test_zona_waktu_indonesia_berlabel_dan_dapat_disaring_per_negara(): void
    {
        $id = $this->lookup()->timezones('id');

        $this->assertSame(['Asia/Jakarta', 'Asia/Jayapura', 'Asia/Makassar', 'Asia/Pontianak'], array_map(fn ($z) => $z->identifier, $id));
        $this->assertSame('WIB', collect($id)->firstWhere('identifier', 'Asia/Jakarta')->abbreviation);
        foreach ($this->lookup()->timezones() as $zone) {
            new \DateTimeZone($zone->identifier); // tiap nilai valid untuk PHP (melempar bila tidak)
        }
    }

    public function test_daftar_nilai_jenis_kelamin_mempertahankan_kunci_lama(): void
    {
        $options = $this->lookup()->valueOptions(ReferenceLookup::SET_GENDER);

        $this->assertSame(['male', 'female', 'other', 'undisclosed'], array_keys($options));
        $this->assertSame('Laki-laki', $this->lookup()->valueLabel('gender', 'male'));
        $this->assertTrue($this->lookup()->valueExists('blood_type', 'ab+'));
        $this->assertFalse($this->lookup()->valueExists('gender', 'robot'));
        $this->assertSame([], $this->lookup()->values('tidak_ada'));
        $this->assertCount(9, $this->lookup()->values(ReferenceLookup::SET_RELIGION));
        $this->assertSame('islam', $this->lookup()->values(ReferenceLookup::SET_RELIGION)[0]->code, 'urut menurut sort_order');
    }

    public function test_katalog_dataset_mencatat_sumber_lisensi_dan_jumlah_baris(): void
    {
        $catalog = collect($this->lookup()->datasets())->keyBy('key');

        $this->assertCount(10, $catalog);
        $this->assertSame(249, $catalog['countries']->rowCount);
        $this->assertNotNull($catalog['countries']->loadedAt);
        $this->assertSame(0, $catalog['regions']->rowCount, 'wilayah dimuat terpisah lewat reference:import-regions');
        $this->assertNull($catalog['regions']->loadedAt);
        $this->assertSame('secondary', $catalog['regions']->verification);
        $this->assertSame('unverified', $catalog['religion']->verification);
        foreach ($catalog as $d) {
            $this->assertStringStartsWith('http', $d->sourceUrl);
            $this->assertNotSame('', $d->license);
        }
    }

    public function test_sinkronisasi_idempoten_id_tetap_dan_jumlah_sama(): void
    {
        $ids = DB::table('ref_countries')->pluck('id', 'alpha2')->all();
        $counts = [
            'countries' => DB::table('ref_countries')->count(), 'currencies' => DB::table('ref_currencies')->count(),
            'values' => DB::table('ref_values')->count(), 'datasets' => DB::table('ref_datasets')->count(),
        ];

        $this->artisan('reference:sync')->expectsOutputToContain('Data acuan disinkronkan.')->assertSuccessful();
        app(ReferenceDataLoader::class)->loadAll();

        $this->assertSame($ids, DB::table('ref_countries')->pluck('id', 'alpha2')->all());
        $this->assertSame($counts['countries'], DB::table('ref_countries')->count());
        $this->assertSame($counts['currencies'], DB::table('ref_currencies')->count());
        $this->assertSame($counts['values'], DB::table('ref_values')->count());
        $this->assertSame($counts['datasets'], DB::table('ref_datasets')->count());
    }

    public function test_sinkronisasi_memulihkan_baris_yang_diubah_dan_cache_ikut_diperbarui(): void
    {
        $this->assertSame('Indonesia', $this->lookup()->country('ID')?->nameId); // mengisi cache

        DB::table('ref_countries')->where('alpha2', 'ID')->update(['name_id' => 'Rusak', 'is_active' => false]);
        DB::table('ref_values')->where('set_key', 'gender')->where('code', 'male')->update(['label_id' => 'Rusak']);
        app(ReferenceDataLoader::class)->loadAll();

        $this->assertSame('Indonesia', $this->lookup()->country('ID')?->nameId);
        $this->assertSame('Laki-laki', $this->lookup()->valueLabel('gender', 'male'));
    }

    public function test_baris_acuan_nonaktif_tidak_muncul_di_kontrak_baca(): void
    {
        DB::table('ref_values')->where('set_key', 'gender')->where('code', 'other')->update(['is_active' => false]);
        DB::table('ref_currencies')->where('code', 'USD')->update(['is_active' => false]);
        app(ReferenceCache::class)->bump();

        $this->assertFalse($this->lookup()->valueExists('gender', 'other'));
        $this->assertNull($this->lookup()->currency('USD'));
    }

    public function test_constraint_database_menjaga_format_kode_acuan(): void
    {
        $bad = [
            ['ref_countries', ['alpha2' => 'idn', 'alpha3' => 'ZZZ', 'numeric' => '999', 'name_id' => 'x', 'name_en' => 'x']],
            ['ref_currencies', ['code' => 'ZZZ', 'numeric' => '99', 'name_id' => 'x', 'name_en' => 'x', 'kind' => 'currency']],
            ['ref_currencies', ['code' => 'ZZY', 'numeric' => '998', 'name_id' => 'x', 'name_en' => 'x', 'kind' => 'bitcoin']],
            ['ref_values', ['set_key' => 'Gender', 'code' => 'x', 'label_id' => 'x']],
            ['ref_values', ['set_key' => 'gender', 'code' => 'x', 'label_id' => ' ']],
            ['ref_values', ['set_key' => 'gender', 'code' => 'male', 'label_id' => 'duplikat']],
        ];

        foreach ($bad as [$table, $row]) {
            try {
                DB::transaction(fn () => DB::table($table)->insert($row + ['id' => (string) Str::uuid7(), 'created_at' => now(), 'updated_at' => now()]));
                $this->fail("seharusnya ditolak: $table ".json_encode($row));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
