<?php

declare(strict_types=1);

namespace App\Modules\Family\Contracts;

/** Perwalian anak (PRD §5.6): wali = pengelola akun anak atau orang tua/wali aktif lewat relasi. */
interface GuardianLookup
{
    /** @return list<string> person id orang tua/wali yang relasinya masih aktif */
    public function guardianPersonIds(string $childPersonId): array;

    /** Apakah $guardianUserId adalah wali $childUserId (anak berperan child di rumah tangga itu; keduanya anggota aktif). */
    public function isGuardianOf(string $guardianUserId, string $childUserId, string $householdId): bool;
}
