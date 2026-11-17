<?php

declare(strict_types=1);

namespace App\Modules\Reference\Data;

/** Entri katalog dataset acuan (sumber, versi, lisensi, status verifikasi). */
final readonly class DatasetView
{
    public function __construct(
        public string $key,
        public string $name,
        public string $description,
        public string $sourceName,
        public string $sourceUrl,
        public string $license,
        public string $version,
        public string $verification,
        public int $rowCount,
        public ?string $loadedAt,
        public ?string $steward,
        public ?string $notes,
    ) {}

    /** @return array<string, string|int|null> */
    public function toArray(): array
    {
        return [
            'key' => $this->key, 'name' => $this->name, 'description' => $this->description, 'source' => $this->sourceName,
            'source_url' => $this->sourceUrl, 'license' => $this->license, 'version' => $this->version,
            'verification' => $this->verification, 'row_count' => $this->rowCount, 'loaded_at' => $this->loadedAt,
            'steward' => $this->steward, 'notes' => $this->notes,
        ];
    }
}
