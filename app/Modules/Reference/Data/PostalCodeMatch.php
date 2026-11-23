<?php

declare(strict_types=1);

namespace App\Modules\Reference\Data;

/** Satu kelurahan/desa yang memakai sebuah kode pos, lengkap dengan rantai wilayahnya. */
final readonly class PostalCodeMatch
{
    /**
     * @param  list<string>  $pathCodes  kode provinsi, kabupaten/kota, kecamatan, kelurahan/desa (berurutan)
     * @param  list<string>  $pathNames  nama pada tingkat yang sama
     */
    public function __construct(
        public string $postalCode,
        public string $villageCode,
        public array $pathCodes,
        public array $pathNames,
    ) {}

    /** Gaya alamat Indonesia, dari yang terdalam: "Gegerkalong, Sukasari, Kota Bandung, Jawa Barat". */
    public function label(): string
    {
        return implode(', ', array_reverse($this->pathNames));
    }

    /** @return array{postal_code: string, village_code: string, label: string, path_codes: list<string>, path_names: list<string>} */
    public function toArray(): array
    {
        return [
            'postal_code' => $this->postalCode,
            'village_code' => $this->villageCode,
            'label' => $this->label(),
            'path_codes' => $this->pathCodes,
            'path_names' => $this->pathNames,
        ];
    }
}
