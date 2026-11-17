<?php

declare(strict_types=1);

namespace App\Modules\Communication\Infrastructure;

use App\Modules\Communication\Application\GuardianDirectory;
use App\Modules\Family\Contracts\GuardianLookup;

/** Wali = orang tua/wali aktif menurut kontrak perwalian modul Family. */
final class RelationshipGuardianDirectory implements GuardianDirectory
{
    public function __construct(private readonly GuardianLookup $guardians) {}

    public function guardianPersonIds(string $childPersonId): array
    {
        return $this->guardians->guardianPersonIds($childPersonId);
    }
}
