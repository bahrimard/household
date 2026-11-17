<?php

declare(strict_types=1);

namespace App\Modules\Location\Domain;

use App\Shared\Domain\DomainRuleViolation;

/** Koordinat WGS84 yang tervalidasi. */
final readonly class Coordinates
{
    private function __construct(public float $latitude, public float $longitude) {}

    public static function of(mixed $latitude, mixed $longitude): self
    {
        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            throw new DomainRuleViolation('Koordinat harus berupa angka.', 'latitude');
        }
        $lat = (float) $latitude;
        $lng = (float) $longitude;

        if (! is_finite($lat) || ! is_finite($lng) || $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            throw new DomainRuleViolation('Koordinat di luar rentang yang valid.', 'latitude');
        }

        return new self($lat, $lng);
    }

    /** Pembulatan ±1 km (2 desimal) untuk berbagi "perkiraan". */
    public function approximate(): self
    {
        return new self(round($this->latitude, 2), round($this->longitude, 2));
    }

    public function latitudeString(): string
    {
        return number_format($this->latitude, 7, '.', '');
    }

    public function longitudeString(): string
    {
        return number_format($this->longitude, 7, '.', '');
    }

    /** Tautan ke OpenStreetMap (tanpa library peta). */
    public function openStreetMapUrl(int $zoom = 17): string
    {
        $lat = $this->latitudeString();
        $lng = $this->longitudeString();

        return "https://www.openstreetmap.org/?mlat={$lat}&mlon={$lng}#map={$zoom}/{$lat}/{$lng}";
    }
}
