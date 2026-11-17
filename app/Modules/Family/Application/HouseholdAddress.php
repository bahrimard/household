<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Reference\Contracts\ReferenceLookup;
use App\Modules\Reference\Contracts\RegionDirectory;
use App\Shared\Domain\DomainRuleViolation;

/**
 * Menormalkan alamat rumah tangga: negara harus dikenal, dan wilayah bertingkat hanya berlaku untuk Indonesia.
 *  - Indonesia + kode wilayah: rantai divalidasi, lalu `state` dan `regional` (teks lama) diisi dari nama resmi
 *    supaya konsumen teks lama tetap mendapat nilai yang benar.
 *  - Negara lain: kode wilayah dikosongkan; teks bebas `state`/`regional` dipakai apa adanya.
 */
final class HouseholdAddress
{
    public const REGION_KEYS = ['province_code', 'regency_code', 'district_code', 'village_code'];

    public function __construct(
        private readonly RegionDirectory $regions,
        private readonly ReferenceLookup $reference,
    ) {}

    /**
     * @param  array<string, mixed>  $data  masukan; kunci region_* hanya diproses bila ada
     * @return array<string, mixed> kolom tambahan untuk disimpan (kode wilayah dan nama teks)
     */
    public function normalize(array $data, ?string $currentCountry = null): array
    {
        $country = strtoupper((string) ($data['country_code'] ?? $currentCountry ?? 'ID'));
        if ($this->reference->country($country) === null) {
            throw new DomainRuleViolation('Negara tidak dikenal.', 'country_code');
        }

        $touchesRegion = count(array_intersect(self::REGION_KEYS, array_keys($data))) > 0;

        if ($country !== 'ID') {
            $countryChanged = $currentCountry !== null && $currentCountry !== $country;

            return $touchesRegion || $countryChanged ? array_fill_keys(self::REGION_KEYS, null) : [];
        }

        if (! $touchesRegion) {
            return [];
        }

        $codes = [];
        foreach (self::REGION_KEYS as $key) {
            $value = $data[$key] ?? null;
            $codes[$key] = is_string($value) && $value !== '' ? $value : null;
        }

        if (! $this->regions->isValidSelection($codes['province_code'], $codes['regency_code'], $codes['district_code'], $codes['village_code'])) {
            throw new DomainRuleViolation('Pilihan wilayah tidak sah. Pilih berurutan: provinsi, kabupaten/kota, kecamatan, lalu kelurahan/desa.', 'province_code');
        }

        $deepest = $codes['village_code'] ?? $codes['district_code'] ?? $codes['regency_code'] ?? $codes['province_code'];
        $path = $deepest === null ? null : $this->regions->path($deepest);

        // Teks lama ikut diperbarui (atau dikosongkan) agar tidak bertentangan dengan kode.
        return $codes + [
            'state' => $path?->nameAt(1),
            'regional' => $path?->nameAt(2),
        ];
    }
}
