<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Data;

final readonly class SearchResult
{
    public function __construct(
        public string $type,        // mis. 'Transaksi', 'Aset', 'Acara'
        public string $title,
        public ?string $subtitle,
        public string $url,
    ) {}
}
