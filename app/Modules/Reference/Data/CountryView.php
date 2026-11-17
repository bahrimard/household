<?php

declare(strict_types=1);

namespace App\Modules\Reference\Data;

/** Negara (ISO 3166-1). */
final readonly class CountryView
{
    public function __construct(
        public string $alpha2,
        public string $alpha3,
        public string $numeric,
        public string $nameId,
        public string $nameEn,
        public ?string $dialCode,
        public ?string $currencyCode,
    ) {}

    /** @return array<string, ?string> */
    public function toArray(): array
    {
        return [
            'alpha2' => $this->alpha2, 'alpha3' => $this->alpha3, 'numeric' => $this->numeric,
            'name' => $this->nameId, 'name_en' => $this->nameEn, 'dial_code' => $this->dialCode, 'currency_code' => $this->currencyCode,
        ];
    }
}
