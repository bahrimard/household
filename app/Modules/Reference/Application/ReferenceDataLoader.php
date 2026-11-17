<?php

declare(strict_types=1);

namespace App\Modules\Reference\Application;

use App\Modules\Reference\Infrastructure\ReferenceCache;
use App\Shared\Domain\DomainRuleViolation;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Memuat data acuan non-wilayah dari berkas JSON modul ke database. Idempotent: upsert menurut kunci alami,
 * baris yang tidak ada lagi di berkas dinonaktifkan (tidak dihapus) agar data lama tetap merujuk nilai valid.
 */
final class ReferenceDataLoader
{
    public function __construct(private readonly ReferenceCache $cache) {}

    public static function dataPath(string $file = ''): string
    {
        return dirname(__DIR__).'/Resources/data'.($file === '' ? '' : '/'.$file);
    }

    /** @return array<string, int> jumlah baris per dataset */
    public function loadAll(): array
    {
        $counts = DB::transaction(function () {
            $this->loadCatalog();

            return [
                'countries' => $this->loadCountries(),
                'currencies' => $this->loadCurrencies(),
                'timezones' => $this->loadTimezones(),
                'languages' => $this->loadLanguages(),
            ] + $this->loadValues();
        });
        $this->cache->bump();

        return $counts;
    }

    public function loadCatalog(): void
    {
        $now = now();
        $rows = array_map(fn (array $d) => [
            'id' => (string) Str::uuid7(),
            'key' => $d['key'], 'name' => $d['name'], 'description' => $d['description'], 'steward' => $d['steward'] ?? null,
            'source_name' => $d['source_name'], 'source_url' => $d['source_url'], 'license' => $d['license'],
            'version' => $d['version'], 'verification' => $d['verification'], 'notes' => $d['notes'] ?? null,
            'created_at' => $now, 'updated_at' => $now,
        ], $this->json('datasets.json'));

        DB::table('ref_datasets')->upsert(
            $rows, ['key'],
            ['name', 'description', 'steward', 'source_name', 'source_url', 'license', 'version', 'verification', 'notes', 'updated_at'],
        );
    }

    public function loadCountries(): int
    {
        $now = now();
        $rows = array_map(fn (array $c) => [
            'id' => (string) Str::uuid7(), 'alpha2' => $c['alpha2'], 'alpha3' => $c['alpha3'], 'numeric' => $c['numeric'],
            'name_id' => $c['name_id'], 'name_en' => $c['name_en'], 'dial_code' => $c['dial_code'], 'currency_code' => $c['currency_code'],
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], $this->json('countries.json'));

        $this->upsert('ref_countries', $rows, 'alpha2', ['alpha3', 'numeric', 'name_id', 'name_en', 'dial_code', 'currency_code', 'is_active', 'updated_at']);

        return $this->finish('countries', 'ref_countries', array_column($rows, 'alpha2'), 'alpha2');
    }

    public function loadCurrencies(): int
    {
        $now = now();
        $rows = array_map(fn (array $c) => [
            'id' => (string) Str::uuid7(), 'code' => $c['code'], 'numeric' => $c['numeric'], 'minor_unit' => $c['minor_unit'],
            'name_id' => $c['name_id'], 'name_en' => $c['name_en'], 'kind' => $c['kind'],
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], $this->json('currencies.json'));

        $this->upsert('ref_currencies', $rows, 'code', ['numeric', 'minor_unit', 'name_id', 'name_en', 'kind', 'is_active', 'updated_at']);

        return $this->finish('currencies', 'ref_currencies', array_column($rows, 'code'), 'code');
    }

    /** Hanya identifier yang dikenal tzdata PHP runtime yang dimuat, supaya tiap nilai pasti bisa dipakai DateTimeZone. */
    public function loadTimezones(): int
    {
        $known = array_flip(DateTimeZone::listIdentifiers());
        $now = now();
        $rows = [];
        foreach ($this->json('timezones.json') as $z) {
            if (! isset($known[$z['identifier']])) {
                continue;
            }
            $rows[] = [
                'id' => (string) Str::uuid7(), 'identifier' => $z['identifier'], 'country_alpha2' => $z['country_alpha2'],
                'comment' => $z['comment'], 'abbreviation' => $z['abbreviation'],
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        $this->upsert('ref_timezones', $rows, 'identifier', ['country_alpha2', 'comment', 'abbreviation', 'is_active', 'updated_at']);

        return $this->finish('timezones', 'ref_timezones', array_column($rows, 'identifier'), 'identifier');
    }

    public function loadLanguages(): int
    {
        $now = now();
        $rows = array_map(fn (array $l) => [
            'id' => (string) Str::uuid7(), 'alpha2' => $l['alpha2'], 'name_id' => $l['name_id'], 'name_en' => $l['name_en'],
            'is_supported' => $l['is_supported'], 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], $this->json('languages.json'));

        $this->upsert('ref_languages', $rows, 'alpha2', ['name_id', 'name_en', 'is_supported', 'is_active', 'updated_at']);

        return $this->finish('languages', 'ref_languages', array_column($rows, 'alpha2'), 'alpha2');
    }

    /** @return array<string, int> */
    public function loadValues(): array
    {
        $now = now();
        $counts = [];
        foreach ($this->json('values.json') as $set => $items) {
            $rows = array_map(fn (array $v) => [
                'id' => (string) Str::uuid7(), 'set_key' => $set, 'code' => $v['code'], 'label_id' => $v['label_id'],
                'label_en' => $v['label_en'] ?? null, 'sort_order' => $v['sort_order'] ?? 0,
                'attributes' => isset($v['attributes']) ? json_encode($v['attributes'], JSON_THROW_ON_ERROR) : null,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ], $items);

            DB::table('ref_values')->upsert($rows, ['set_key', 'code'], ['label_id', 'label_en', 'sort_order', 'attributes', 'is_active', 'updated_at']);
            DB::table('ref_values')->where('set_key', $set)->whereNotIn('code', array_column($rows, 'code'))->update(['is_active' => false, 'updated_at' => $now]);
            $this->touchCatalog($set, count($rows));
            $counts[$set] = count($rows);
        }

        return $counts;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $update
     */
    private function upsert(string $table, array $rows, string $key, array $update): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->upsert($chunk, [$key], $update);
        }
    }

    /** @param  list<string>  $keep */
    private function finish(string $dataset, string $table, array $keep, string $keyColumn): int
    {
        DB::table($table)->whereNotIn($keyColumn, $keep)->where('is_active', true)->update(['is_active' => false, 'updated_at' => now()]);
        $this->touchCatalog($dataset, count($keep));

        return count($keep);
    }

    private function touchCatalog(string $key, int $count): void
    {
        DB::table('ref_datasets')->where('key', $key)->update(['row_count' => $count, 'loaded_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<mixed> */
    private function json(string $file): array
    {
        $raw = file_get_contents(self::dataPath($file));
        if ($raw === false) {
            throw new DomainRuleViolation('Berkas data referensi tidak ditemukan: '.$file);
        }

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }
}
