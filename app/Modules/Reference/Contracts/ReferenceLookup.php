<?php

declare(strict_types=1);

namespace App\Modules\Reference\Contracts;

use App\Modules\Reference\Data\CountryView;
use App\Modules\Reference\Data\CurrencyView;
use App\Modules\Reference\Data\DatasetView;
use App\Modules\Reference\Data\LanguageView;
use App\Modules\Reference\Data\ReferenceValueView;
use App\Modules\Reference\Data\TimezoneView;

/**
 * Kontrak baca data referensi non-wilayah: negara (ISO 3166-1), mata uang (ISO 4217), zona waktu (IANA),
 * bahasa (ISO 639-1), dan daftar acuan kecil (jenis kelamin, agama, status perkawinan, golongan darah, pendidikan).
 * Hanya baris aktif yang dikembalikan.
 */
interface ReferenceLookup
{
    public const SET_GENDER = 'gender';

    public const SET_RELIGION = 'religion';

    public const SET_MARITAL_STATUS = 'marital_status';

    public const SET_BLOOD_TYPE = 'blood_type';

    public const SET_EDUCATION_LEVEL = 'education_level';

    /** @return list<CountryView> urut nama (Indonesia) */
    public function countries(): array;

    public function country(string $alpha2): ?CountryView;

    /**
     * @param  bool  $onlyCurrencies  true = tanpa dana, logam, dan kode khusus (XXX, XDR, ...)
     * @return list<CurrencyView>
     */
    public function currencies(bool $onlyCurrencies = true): array;

    public function currency(string $code): ?CurrencyView;

    /** @return list<TimezoneView> */
    public function timezones(?string $countryAlpha2 = null): array;

    public function timezoneExists(string $identifier): bool;

    /** @return list<LanguageView> */
    public function languages(bool $supportedOnly = false): array;

    /** @return list<ReferenceValueView> urut `sort_order` */
    public function values(string $set): array;

    /**
     * Pasangan kode => label (Indonesia) siap pakai untuk <select>.
     *
     * @return array<string, string>
     */
    public function valueOptions(string $set): array;

    public function valueExists(string $set, string $code): bool;

    public function valueLabel(string $set, string $code): ?string;

    /** Katalog dataset: sumber, versi, lisensi, dan status verifikasi tiap dataset. @return list<DatasetView> */
    public function datasets(): array;
}
