<?php

declare(strict_types=1);

namespace App\Modules\Audit\Contracts;

use App\Modules\Audit\Data\AuditEntry;

/** Pembacaan jejak audit suatu subjek (hanya baca). Pemanggil wajib sudah memeriksa otorisasi atas subjek itu. */
interface AuditReader
{
    /** @return list<AuditEntry> urut naik menurut waktu */
    public function forSubject(string $subjectType, string $subjectId, int $limit = 100): array;
}
