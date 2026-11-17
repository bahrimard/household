<?php

declare(strict_types=1);

namespace App\Modules\Reference\Data;

/** Nilai pada daftar acuan kecil (jenis kelamin, agama, status perkawinan, golongan darah, pendidikan). */
final readonly class ReferenceValueView
{
    public function __construct(
        public string $set,
        public string $code,
        public string $labelId,
        public ?string $labelEn,
        public int $sortOrder,
    ) {}

    /** @return array<string, string|int|null> */
    public function toArray(): array
    {
        return ['code' => $this->code, 'label' => $this->labelId, 'label_en' => $this->labelEn, 'sort_order' => $this->sortOrder];
    }
}
