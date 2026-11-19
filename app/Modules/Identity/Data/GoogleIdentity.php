<?php

declare(strict_types=1);

namespace App\Modules\Identity\Data;

/** Identitas yang dibaca dari Google setelah email-nya terbukti terverifikasi. */
final readonly class GoogleIdentity
{
    public function __construct(
        public string $subject,
        public string $email,
        public string $name,
    ) {}
}
