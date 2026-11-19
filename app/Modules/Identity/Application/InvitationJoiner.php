<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\InvitationGateway;
use App\Modules\Identity\Models\User;
use App\Shared\Domain\DomainRuleViolation;

/**
 * Menerima undangan atas nama pengguna yang baru saja masuk (kata sandi, 2FA, atau Google). Kegagalan tidak
 * menggagalkan login: pengguna tetap masuk dan mendapat pesan.
 */
final class InvitationJoiner
{
    public function __construct(
        private readonly InvitationGateway $invitations,
        private readonly CurrentHousehold $currentHousehold,
    ) {}

    /** @return array{joined: bool, message: string} */
    public function join(User $user, string $token, bool $confirmRelationship): array
    {
        try {
            $result = $this->invitations->accept($token, (string) $user->id, $user->email, $confirmRelationship);
        } catch (DomainRuleViolation $e) {
            return ['joined' => false, 'message' => $e->getMessage()];
        }

        if ($result['status'] === 'accepted') {
            $this->currentHousehold->switchTo($result['household_id']);

            return ['joined' => true, 'message' => 'Selamat datang! Anda sekarang anggota rumah tangga ini.'];
        }

        return ['joined' => true, 'message' => 'Undangan diterima. Menunggu persetujuan pengelola rumah tangga.'];
    }
}
