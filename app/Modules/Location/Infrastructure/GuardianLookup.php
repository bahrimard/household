<?php

declare(strict_types=1);

namespace App\Modules\Location\Infrastructure;

use App\Modules\Family\Contracts\GuardianLookup as FamilyGuardianLookup;

/**
 * Menentukan apakah seseorang adalah wali anak. Delegasi ke kontrak perwalian modul Family:
 * wali = pengelola akun anak atau orang tua/wali aktif lewat relasi. Orang dewasa tidak pernah dapat diwakili.
 */
final class GuardianLookup
{
    public function __construct(private readonly FamilyGuardianLookup $guardians) {}

    public function isGuardianOf(string $guardianUserId, string $childUserId, string $householdId): bool
    {
        return $this->guardians->isGuardianOf($guardianUserId, $childUserId, $householdId);
    }
}
