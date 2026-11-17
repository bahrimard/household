<?php

declare(strict_types=1);

namespace App\Modules\Reference\Data;

/** Rantai wilayah dari provinsi sampai satuan terdalam yang dipilih. */
final readonly class RegionPath
{
    /** @param  list<RegionView>  $nodes  berurutan dari provinsi */
    public function __construct(public array $nodes) {}

    public function leaf(): ?RegionView
    {
        return $this->nodes === [] ? null : $this->nodes[array_key_last($this->nodes)];
    }

    /** Nama pada tingkat tertentu (1 provinsi ... 4 kelurahan/desa), atau null. */
    public function nameAt(int $level): ?string
    {
        foreach ($this->nodes as $node) {
            if ($node->level === $level) {
                return $node->name;
            }
        }

        return null;
    }

    public function codeAt(int $level): ?string
    {
        foreach ($this->nodes as $node) {
            if ($node->level === $level) {
                return $node->code;
            }
        }

        return null;
    }

    /** Dari yang terdalam ke provinsi, gaya alamat Indonesia: "Gambir, Kota Administrasi Jakarta Pusat, Daerah Khusus Ibukota Jakarta". */
    public function label(): string
    {
        return implode(', ', array_map(fn (RegionView $n) => $n->name, array_reverse($this->nodes)));
    }
}
