<?php

declare(strict_types=1);

namespace App\Modules\Audit\Contracts;

/**
 * Pencatat jejak audit append-only (PRD §16.1, §14.4).
 * Dipakai semua modul untuk aksi sensitif; tabelnya tidak bisa diubah atau dihapus (trigger DB).
 */
interface Auditor
{
    /**
     * @param  array<string, mixed>  $metadata  Jangan memasukkan rahasia (password, token, isi catatan).
     */
    public function record(
        string $action,
        ?string $householdId = null,
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $metadata = [],
        ?string $userId = null,
    ): void;

    /** Catat akses/unduh file (PRD §15.3 file_access_logs). */
    public function fileAccess(
        string $fileType,
        string $fileId,
        string $action,
        ?string $householdId = null,
        ?string $userId = null,
    ): void;
}
