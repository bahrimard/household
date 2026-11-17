<?php

declare(strict_types=1);

namespace App\Modules\Reference\Data;

/** Zona waktu IANA. `abbreviation` terisi untuk zona Indonesia (WIB/WITA/WIT). */
final readonly class TimezoneView
{
    public function __construct(
        public string $identifier,
        public ?string $countryAlpha2,
        public ?string $comment,
        public ?string $abbreviation,
    ) {}

    /** @return array<string, ?string> */
    public function toArray(): array
    {
        return [
            'identifier' => $this->identifier, 'country' => $this->countryAlpha2,
            'comment' => $this->comment, 'abbreviation' => $this->abbreviation,
        ];
    }
}
