<?php

declare(strict_types=1);

namespace Tests\Unit\Reference;

use App\Modules\Reference\Application\ReferenceDataLoader;
use App\Modules\Reference\Application\RegionImporter;
use App\Modules\Reference\Domain\RegionCode;
use App\Modules\Reference\Domain\RegionKind;
use App\Modules\Reference\Infrastructure\ReferenceCache;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Integritas berkas data yang ikut modul (tanpa database): menjaga snapshot tidak rusak saat diperbarui.
 * Angka resmi: Kepmendagri 300.2.2-2430/2025 (rekap pada ADR-0004).
 */
final class BundledDatasetTest extends TestCase
{
    private static ?array $regions = null;

    /** @return array<string, string> */
    private function regions(): array
    {
        return self::$regions ??= (new RegionImporter(new ReferenceCache))->read(RegionImporter::bundledPath());
    }

    /** @return array<mixed> */
    private function json(string $file): array
    {
        return json_decode((string) file_get_contents(ReferenceDataLoader::dataPath($file)), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_jumlah_wilayah_sesuai_rekap_resmi(): void
    {
        $kinds = [];
        foreach (array_keys($this->regions()) as $code) {
            $k = RegionCode::of((string) $code)->kind()->value;
            $kinds[$k] = ($kinds[$k] ?? 0) + 1;
        }

        $this->assertCount(91599, $this->regions());
        $this->assertSame(38, $kinds['provinsi']);
        $this->assertSame(416, $kinds['kabupaten']);
        $this->assertSame(98, $kinds['kota']);
        $this->assertSame(7285, $kinds['kecamatan']);
        $this->assertSame(8496, $kinds['kelurahan']);
        $this->assertSame(75266, $kinds['desa']);
    }

    public function test_hierarki_utuh_tanpa_yatim_dan_nama_valid(): void
    {
        $regions = $this->regions();
        $orphans = [];
        $badNames = [];
        foreach ($regions as $code => $name) {
            $code = (string) $code;
            $parent = RegionCode::of($code)->parent();
            if ($parent !== null && ! isset($regions[$parent->value])) {
                $orphans[] = $code;
            }
            if (trim($name) === '' || mb_strlen($name) > 100 || $name !== trim($name) || preg_match('/[\x00-\x1F]/', $name)) {
                $badNames[] = $code;
            }
        }

        $this->assertSame([], $orphans);
        $this->assertSame([], $badNames);
    }

    public function test_provinsi_dan_kabupaten_kota_bernama_sesuai_awalan_resmi(): void
    {
        $regions = $this->regions();
        foreach ($regions as $code => $name) {
            $kind = RegionCode::of((string) $code)->kind();
            if ($kind === RegionKind::Kota) {
                $this->assertStringStartsWith('Kota ', $name, (string) $code);
            }
            if ($kind === RegionKind::Kabupaten) {
                $this->assertStringStartsWith('Kabupaten ', $name, (string) $code);
            }
        }
        $this->assertSame('Daerah Khusus Ibukota Jakarta', $regions['31']);
        $this->assertSame('Kota Bandung', $regions['32.73']);
    }

    public function test_rekap_per_tingkat_pada_source_hashes_sama_dengan_isi_berkas(): void
    {
        $meta = $this->json('source-hashes.json');
        $levels = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
        foreach (array_keys($this->regions()) as $code) {
            $levels[RegionCode::of((string) $code)->level()]++;
        }

        $this->assertSame(array_map('intval', array_values($meta['regions']['levels'])), array_values($levels));
        $this->assertSame($meta['regions']['rows'], count($this->regions()));
    }

    public function test_negara_iso_3166_lengkap_dan_unik(): void
    {
        $countries = $this->json('countries.json');
        $this->assertCount(249, $countries);
        foreach (['alpha2', 'alpha3', 'numeric'] as $key) {
            $values = array_column($countries, $key);
            $this->assertCount(249, array_unique($values), "$key harus unik");
        }
        $byCode = array_column($countries, null, 'alpha2');
        $this->assertSame('IDN', $byCode['ID']['alpha3']);
        $this->assertSame('360', $byCode['ID']['numeric']);
        $this->assertSame('Indonesia', $byCode['ID']['name_id']);
        $this->assertSame('IDR', $byCode['ID']['currency_code']);
        foreach ($countries as $c) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $c['alpha2']);
            $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $c['alpha3']);
            $this->assertMatchesRegularExpression('/^\d{3}$/', $c['numeric']);
            $this->assertNotSame('', trim($c['name_id']));
        }
    }

    public function test_mata_uang_iso_4217_dan_mata_uang_negara_ada_di_daftar(): void
    {
        $currencies = $this->json('currencies.json');
        $codes = array_column($currencies, 'code');
        $this->assertSame(count($codes), count(array_unique($codes)));
        $by = array_column($currencies, null, 'code');

        $this->assertSame(2, $by['IDR']['minor_unit']);
        $this->assertSame(0, $by['JPY']['minor_unit']);
        $this->assertSame(3, $by['KWD']['minor_unit']);
        $this->assertSame('currency', $by['IDR']['kind']);
        $this->assertSame('metal', $by['XAU']['kind']);
        $this->assertSame('special', $by['XXX']['kind']);
        $this->assertSame('fund', $by['CHE']['kind']);
        foreach ($currencies as $c) {
            $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $c['code']);
            $this->assertMatchesRegularExpression('/^\d{3}$/', $c['numeric']);
            $this->assertContains($c['kind'], ['currency', 'fund', 'metal', 'special']);
        }

        // Mata uang utama tiap negara harus ada di daftar aktif (kecuali yang sengaja kosong).
        $missing = [];
        foreach ($this->json('countries.json') as $country) {
            if ($country['currency_code'] !== null && ! isset($by[$country['currency_code']])) {
                $missing[] = $country['alpha2'].':'.$country['currency_code'];
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_zona_waktu_mengacu_ke_negara_sah_dan_zona_indonesia_berlabel(): void
    {
        $zones = $this->json('timezones.json');
        $countries = array_column($this->json('countries.json'), 'alpha2');
        $ids = array_column($zones, 'identifier');
        $this->assertSame(count($ids), count(array_unique($ids)));
        foreach ($zones as $z) {
            if ($z['country_alpha2'] !== null) {
                $this->assertContains($z['country_alpha2'], $countries, $z['identifier']);
            }
        }
        $by = array_column($zones, null, 'identifier');
        $this->assertSame('WIB', $by['Asia/Jakarta']['abbreviation']);
        $this->assertSame('WITA', $by['Asia/Makassar']['abbreviation']);
        $this->assertSame('WIT', $by['Asia/Jayapura']['abbreviation']);
        $this->assertArrayHasKey('UTC', $by);

        // Hampir semua identifier harus dikenal tzdata PHP (loader membuang yang belum dikenal).
        $known = array_flip(DateTimeZone::listIdentifiers());
        $unknown = array_filter($ids, fn ($id) => ! isset($known[$id]));
        $this->assertLessThanOrEqual(5, count($unknown), 'terlalu banyak zona tak dikenal PHP: '.implode(', ', $unknown));
    }

    public function test_bahasa_dan_daftar_nilai_serta_katalog_konsisten(): void
    {
        $languages = $this->json('languages.json');
        $supported = array_column(array_filter($languages, fn ($l) => $l['is_supported']), 'alpha2');
        sort($supported);
        $this->assertSame(['en', 'id'], $supported);

        $values = $this->json('values.json');
        $catalog = array_column($this->json('datasets.json'), null, 'key');

        $this->assertEqualsCanonicalizing(['gender', 'religion', 'marital_status', 'blood_type', 'education_level'], array_keys($values));
        foreach ($values as $set => $items) {
            $this->assertArrayHasKey($set, $catalog, "dataset $set belum ada di katalog");
            $codes = array_column($items, 'code');
            $this->assertSame(count($codes), count(array_unique($codes)), "kode ganda pada $set");
            foreach ($items as $item) {
                $this->assertMatchesRegularExpression('/^[a-z0-9_+-]+$/', $item['code']);
                $this->assertNotSame('', trim($item['label_id']));
            }
        }
        // Kunci jenis kelamin lama dipertahankan agar data tersimpan tetap sah.
        $this->assertEqualsCanonicalizing(['male', 'female', 'other', 'undisclosed'], array_column($values['gender'], 'code'));

        foreach (['regions', 'countries', 'currencies', 'timezones', 'languages', ...array_keys($values)] as $key) {
            $this->assertArrayHasKey($key, $catalog, "katalog tidak memuat $key");
            $this->assertContains($catalog[$key]['verification'], ['verified', 'secondary', 'unverified']);
            $this->assertNotSame('', $catalog[$key]['source_url']);
            $this->assertNotSame('', $catalog[$key]['license']);
        }
    }
}
