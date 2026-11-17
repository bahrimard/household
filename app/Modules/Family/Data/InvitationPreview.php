<?php

declare(strict_types=1);

namespace App\Modules\Family\Data;

/** Ringkasan undangan untuk modul lain (mis. pendaftaran lewat tautan undangan). */
final readonly class InvitationPreview
{
    public function __construct(
        public string $email,
        public string $householdName,
        public string $status,
        public ?string $relationshipLabel,
    ) {}

    /** Hanya undangan 'pending' (belum diterima, belum kedaluwarsa, belum dicabut) yang bisa dipakai. */
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
