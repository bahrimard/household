<?php

declare(strict_types=1);

namespace App\Modules\Access\Data;

use App\Shared\Domain\DataClassification;

/**
 * Konteks resource untuk evaluasi izin (PRD §2.2): rumah tangga, pemilik (person),
 * klasifikasi data, dan identitas resource untuk pencocokan kebijakan berbagi.
 */
final readonly class ResourceContext
{
    public function __construct(
        public ?string $householdId = null,
        public ?string $ownerPersonId = null,
        public DataClassification $classification = DataClassification::Shared,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
    ) {}

    /** Resource bersama milik rumah tangga (tanpa pemilik pribadi). */
    public static function household(string $householdId): self
    {
        return new self(householdId: $householdId);
    }

    public static function resource(
        string $type,
        string $id,
        ?string $householdId,
        ?string $ownerPersonId = null,
        DataClassification $classification = DataClassification::Shared,
    ): self {
        return new self($householdId, $ownerPersonId, $classification, $type, $id);
    }

    /** Resource pribadi (tanpa rumah tangga): hanya pemilik atau penerima berbagi. */
    public static function personal(string $type, string $id, string $ownerPersonId, DataClassification $classification = DataClassification::Private): self
    {
        return new self(null, $ownerPersonId, $classification, $type, $id);
    }
}
