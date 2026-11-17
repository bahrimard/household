<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Location\Domain\Coordinates;
use Carbon\CarbonInterface;

/** Lokasi terakhir seorang anggota, sebagaimana boleh dilihat penonton. */
final readonly class LocationSnapshot
{
    public function __construct(
        public string $userId,
        public string $name,
        public bool $sharing,
        public ?Coordinates $coordinates = null,
        public ?float $accuracyM = null,
        public ?int $batteryPct = null,
        public ?CarbonInterface $recordedAt = null,
        public bool $approximate = false,
        public ?CarbonInterface $shareExpiresAt = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'user_id' => $this->userId,
            'name' => $this->name,
            'sharing' => $this->sharing,
            'latitude' => $this->coordinates?->latitude,
            'longitude' => $this->coordinates?->longitude,
            'accuracy_m' => $this->accuracyM,
            'battery_pct' => $this->batteryPct,
            'recorded_at' => $this->recordedAt?->toIso8601String(),
            'approximate' => $this->approximate,
            'share_expires_at' => $this->shareExpiresAt?->toIso8601String(),
            'map_url' => $this->coordinates?->openStreetMapUrl(),
        ];
    }
}
