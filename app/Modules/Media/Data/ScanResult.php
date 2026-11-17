<?php

declare(strict_types=1);

namespace App\Modules\Media\Data;

final readonly class ScanResult
{
    public function __construct(public bool $infected, public ?string $signature = null) {}

    public static function clean(): self
    {
        return new self(false);
    }

    public static function infected(string $signature): self
    {
        return new self(true, $signature);
    }
}
