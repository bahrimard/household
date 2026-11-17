<?php

declare(strict_types=1);

namespace App\Modules\Reference\Data;

use App\Modules\Reference\Domain\RegionCode;

/** Satu satuan wilayah administrasi. `name` sudah memuat awalan resmi (mis. "Kota Bandung"). */
final readonly class RegionView
{
    /** Pola regex bentuk kode wilayah, untuk validasi masukan oleh modul lain. */
    public const CODE_PATTERN = RegionCode::PATTERN;

    public function __construct(
        public string $code,
        public string $name,
        public int $level,
        public string $kind,
        public ?string $parentCode,
        public bool $isActive = true,
    ) {}

    /** @return array{code: string, name: string, level: int, kind: string, parent_code: ?string, is_active: bool} */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'level' => $this->level,
            'kind' => $this->kind,
            'parent_code' => $this->parentCode,
            'is_active' => $this->isActive,
        ];
    }
}
