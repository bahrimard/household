<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Contracts;

use App\Modules\Accounting\Data\PostedJournal;
use App\Modules\Accounting\Data\PostJournal;
use App\Shared\Domain\DomainRuleViolation;

/**
 * Pintu masuk tunggal bagi modul lain untuk memposting ke buku besar.
 * Semua aturan akuntansi ditegakkan di sini: seimbang, akun milik rumah tangga & dapat diposting,
 * mata uang sesuai, periode terbuka, jurnal immutable, idempoten bila idempotencyKey sama.
 * Dipanggil di dalam transaksi database milik pemanggil bila ada (nested transaction aman).
 */
interface JournalPoster
{
    /** @throws DomainRuleViolation bila aturan dilanggar */
    public function post(PostJournal $command): PostedJournal;

    /** Membuat jurnal pembalik untuk entri yang sudah diposting. @return string id entri pembalik */
    public function reverse(string $householdId, string $journalEntryId, string $reason, string $userId): string;
}
