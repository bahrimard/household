<?php

declare(strict_types=1);

namespace App\Modules\Reference\Data;

/** Mata uang (ISO 4217). `minorUnit` = jumlah desimal resmi; null bila tidak berlaku (mis. emas). */
final readonly class CurrencyView
{
    public function __construct(
        public string $code,
        public string $numeric,
        public ?int $minorUnit,
        public string $nameId,
        public string $nameEn,
        public string $kind,
    ) {}

    /** @return array<string, string|int|null> */
    public function toArray(): array
    {
        return [
            'code' => $this->code, 'numeric' => $this->numeric, 'minor_unit' => $this->minorUnit,
            'name' => $this->nameId, 'name_en' => $this->nameEn, 'kind' => $this->kind,
        ];
    }
}
