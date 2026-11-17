<?php

declare(strict_types=1);

namespace App\Modules\Family\Contracts;

use App\Modules\Family\Data\InvitationPreview;
use App\Shared\Domain\DomainRuleViolation;

/**
 * Pintu undangan rumah tangga bagi modul lain: dipakai Identity agar penerima undangan dapat mendaftar atau masuk
 * lalu bergabung dalam satu langkah (tanpa verifikasi email terpisah dan tanpa menekan "terima" lagi).
 */
interface InvitationGateway
{
    /** Null bila token tidak dikenal. Status kedaluwarsa dinormalkan. */
    public function preview(string $token): ?InvitationPreview;

    /**
     * Menerima undangan atas nama pengguna yang email-nya cocok dengan undangan.
     *
     * @return array{status: string, household_id: string} status 'accepted' (langsung anggota) atau
     *                                                     'awaiting_approval' (menunggu persetujuan pengelola)
     *
     * @throws DomainRuleViolation undangan tidak berlaku, kedaluwarsa, atau ditujukan untuk email lain
     */
    public function accept(string $token, string $userId, string $userEmail, bool $confirmRelationship): array;
}
