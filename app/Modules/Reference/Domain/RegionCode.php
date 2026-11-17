<?php

declare(strict_types=1);

namespace App\Modules\Reference\Domain;

use App\Shared\Domain\DomainRuleViolation;

/**
 * Kode wilayah Kemendagri: hierarkis, dipisah titik.
 *   provinsi `11` · kabupaten/kota `11.01` · kecamatan `11.01.01` · kelurahan/desa `11.01.01.2001`
 * Segmen kedua >= 71 = kota (01-70 kabupaten); segmen keempat berawalan 1 = kelurahan, selain itu desa.
 * Konvensi ini dicocokkan dengan total resmi (416 kab, 98 kota, 8.496 kelurahan, 75.266 desa) pada ADR-0004.
 */
final readonly class RegionCode
{
    public const PATTERN = '/^\d{2}(\.\d{2}(\.\d{2}(\.\d{4})?)?)?$/';

    private function __construct(public string $value) {}

    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    public static function of(string $value): self
    {
        if (! self::isValid($value)) {
            throw new DomainRuleViolation('Kode wilayah tidak valid: '.$value);
        }

        return new self($value);
    }

    public function level(): int
    {
        return substr_count($this->value, '.') + 1;
    }

    public function parent(): ?self
    {
        $pos = strrpos($this->value, '.');

        return $pos === false ? null : new self(substr($this->value, 0, $pos));
    }

    /**
     * Kode dari akar sampai dirinya sendiri, mis. ['11', '11.01', '11.01.01'].
     *
     * @return list<string>
     */
    public function lineage(): array
    {
        $out = [];
        $acc = '';
        foreach (explode('.', $this->value) as $part) {
            $acc = $acc === '' ? $part : $acc.'.'.$part;
            $out[] = $acc;
        }

        return $out;
    }

    public function isDescendantOf(self $other): bool
    {
        return str_starts_with($this->value, $other->value.'.');
    }

    public function kind(): RegionKind
    {
        $parts = explode('.', $this->value);

        return match (count($parts)) {
            1 => RegionKind::Provinsi,
            2 => (int) $parts[1] >= 71 ? RegionKind::Kota : RegionKind::Kabupaten,
            3 => RegionKind::Kecamatan,
            default => $parts[3][0] === '1' ? RegionKind::Kelurahan : RegionKind::Desa,
        };
    }
}
