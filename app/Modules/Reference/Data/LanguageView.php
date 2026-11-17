<?php

declare(strict_types=1);

namespace App\Modules\Reference\Data;

/** Bahasa (ISO 639-1). `isSupported` = tersedia sebagai bahasa antarmuka aplikasi. */
final readonly class LanguageView
{
    public function __construct(
        public string $alpha2,
        public string $nameId,
        public string $nameEn,
        public bool $isSupported,
    ) {}

    /** @return array<string, string|bool> */
    public function toArray(): array
    {
        return ['alpha2' => $this->alpha2, 'name' => $this->nameId, 'name_en' => $this->nameEn, 'is_supported' => $this->isSupported];
    }
}
