<?php

declare(strict_types=1);

namespace App\Modules\Reference\Infrastructure;

use App\Modules\Reference\Contracts\ReferenceLookup;
use App\Modules\Reference\Data\CountryView;
use App\Modules\Reference\Data\CurrencyView;
use App\Modules\Reference\Data\DatasetView;
use App\Modules\Reference\Data\LanguageView;
use App\Modules\Reference\Data\ReferenceValueView;
use App\Modules\Reference\Data\TimezoneView;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class EloquentReferenceLookup implements ReferenceLookup
{
    public function __construct(private readonly ReferenceCache $cache) {}

    public function countries(): array
    {
        return array_map(
            fn (object $r) => new CountryView(
                (string) $r->alpha2, (string) $r->alpha3, (string) $r->numeric, (string) $r->name_id, (string) $r->name_en,
                $r->dial_code, $r->currency_code === null ? null : trim((string) $r->currency_code),
            ),
            $this->cache->rows('countries', fn () => DB::table('ref_countries')->where('is_active', true)->orderBy('name_id')->get()->all()),
        );
    }

    public function country(string $alpha2): ?CountryView
    {
        $alpha2 = strtoupper($alpha2);
        foreach ($this->countries() as $country) {
            if ($country->alpha2 === $alpha2) {
                return $country;
            }
        }

        return null;
    }

    public function currencies(bool $onlyCurrencies = true): array
    {
        $all = array_map(
            fn (object $r) => new CurrencyView(
                trim((string) $r->code), (string) $r->numeric, $r->minor_unit === null ? null : (int) $r->minor_unit,
                (string) $r->name_id, (string) $r->name_en, (string) $r->kind,
            ),
            $this->cache->rows('currencies', fn () => DB::table('ref_currencies')->where('is_active', true)->orderBy('code')->get()->all()),
        );

        return $onlyCurrencies ? array_values(array_filter($all, fn (CurrencyView $c) => $c->kind === 'currency')) : $all;
    }

    public function currency(string $code): ?CurrencyView
    {
        $code = strtoupper($code);
        foreach ($this->currencies(false) as $currency) {
            if ($currency->code === $code) {
                return $currency;
            }
        }

        return null;
    }

    public function timezones(?string $countryAlpha2 = null): array
    {
        $all = array_map(
            fn (object $r) => new TimezoneView((string) $r->identifier, $r->country_alpha2 === null ? null : trim((string) $r->country_alpha2), $r->comment, $r->abbreviation),
            $this->cache->rows('timezones', fn () => DB::table('ref_timezones')->where('is_active', true)->orderBy('identifier')->get()->all()),
        );

        if ($countryAlpha2 === null) {
            return $all;
        }
        $country = strtoupper($countryAlpha2);

        return array_values(array_filter($all, fn (TimezoneView $z) => $z->countryAlpha2 === $country));
    }

    public function timezoneExists(string $identifier): bool
    {
        foreach ($this->timezones() as $zone) {
            if ($zone->identifier === $identifier) {
                return true;
            }
        }

        return false;
    }

    public function languages(bool $supportedOnly = false): array
    {
        $all = array_map(
            fn (object $r) => new LanguageView(trim((string) $r->alpha2), (string) $r->name_id, (string) $r->name_en, (bool) $r->is_supported),
            $this->cache->rows('languages', fn () => DB::table('ref_languages')->where('is_active', true)->orderBy('name_id')->get()->all()),
        );

        return $supportedOnly ? array_values(array_filter($all, fn (LanguageView $l) => $l->isSupported)) : $all;
    }

    public function values(string $set): array
    {
        return array_map(
            fn (object $r) => new ReferenceValueView((string) $r->set_key, (string) $r->code, (string) $r->label_id, $r->label_en, (int) $r->sort_order),
            $this->cache->rows('values.'.$set, fn () => DB::table('ref_values')->where('set_key', $set)->where('is_active', true)->orderBy('sort_order')->orderBy('code')->get()->all()),
        );
    }

    public function valueOptions(string $set): array
    {
        $options = [];
        foreach ($this->values($set) as $value) {
            $options[$value->code] = $value->labelId;
        }

        return $options;
    }

    public function valueExists(string $set, string $code): bool
    {
        return $this->valueLabel($set, $code) !== null;
    }

    public function valueLabel(string $set, string $code): ?string
    {
        foreach ($this->values($set) as $value) {
            if ($value->code === $code) {
                return $value->labelId;
            }
        }

        return null;
    }

    public function datasets(): array
    {
        return array_map(
            fn (object $r) => new DatasetView(
                (string) $r->key, (string) $r->name, (string) $r->description, (string) $r->source_name, (string) $r->source_url,
                (string) $r->license, (string) $r->version, (string) $r->verification, (int) $r->row_count,
                $r->loaded_at === null ? null : Carbon::parse($r->loaded_at)->toIso8601String(), $r->steward, $r->notes,
            ),
            DB::table('ref_datasets')->orderBy('key')->get()->all(),
        );
    }
}
