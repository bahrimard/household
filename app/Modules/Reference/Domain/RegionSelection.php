<?php

declare(strict_types=1);

namespace App\Modules\Reference\Domain;

/**
 * Pilihan alamat bertingkat. Aturan: tingkat bawah hanya boleh diisi bila tingkat di atasnya terisi,
 * dan tiap kode harus turunan langsung dari kode di atasnya. Keberadaan kode dicek terpisah oleh direktori wilayah.
 */
final readonly class RegionSelection
{
    /** @param  list<RegionCode>  $codes */
    private function __construct(public array $codes) {}

    /** @return self|null null bila bentuknya salah (celah tingkat, kode bukan turunan, atau format tidak valid) */
    public static function tryFrom(?string $province, ?string $regency = null, ?string $district = null, ?string $village = null): ?self
    {
        $codes = [];
        $gap = false;
        foreach ([$province, $regency, $district, $village] as $i => $raw) {
            $raw = $raw === '' ? null : $raw;
            if ($raw === null) {
                $gap = true;

                continue;
            }
            if ($gap || ! RegionCode::isValid($raw)) {
                return null;
            }
            $code = RegionCode::of($raw);
            if ($code->level() !== $i + 1) {
                return null;
            }
            if ($i > 0 && $code->parent()?->value !== $codes[$i - 1]->value) {
                return null;
            }
            $codes[] = $code;
        }

        return new self($codes);
    }

    public function isEmpty(): bool
    {
        return $this->codes === [];
    }

    /** @return list<string> */
    public function values(): array
    {
        return array_map(fn (RegionCode $c) => $c->value, $this->codes);
    }
}
