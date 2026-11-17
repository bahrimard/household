<?php

declare(strict_types=1);

namespace App\Modules\Communication\Application;

use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Communication\Models\ConversationMember;
use App\Modules\Communication\Models\Message;
use App\Modules\Communication\Models\PrivateNote;
use App\Modules\Family\Events\HouseholdCreated;
use App\Modules\Family\Events\MemberJoined;
use App\Modules\Family\Events\MemberRemoved;
use App\Modules\Identity\Events\UserAnonymized;

/** Menghubungkan peristiwa modul lain dengan keanggotaan percakapan dan penghapusan data pribadi. */
final class CommunicationListeners
{
    public function __construct(
        private readonly ConversationService $conversations,
        private readonly SharingPolicies $sharing,
    ) {}

    public function onHouseholdCreated(HouseholdCreated $event): void
    {
        $this->conversations->ensureHouseholdConversation($event->householdId);
    }

    public function onMemberJoined(MemberJoined $event): void
    {
        $this->conversations->ensureHouseholdConversation($event->householdId);
    }

    /** Pengeluaran dari rumah tangga memutus keanggotaan semua percakapan rumah tangga itu (akses juga diperiksa ulang saat baca). */
    public function onMemberRemoved(MemberRemoved $event): void
    {
        if ($event->userId !== null) {
            $this->conversations->removeUserFromHousehold($event->householdId, $event->userId);
        }
    }

    /** Akun dihapus: pesan dikosongkan dan dihapus lunak, catatan dihapus permanen (data pribadi), keanggotaan diakhiri. */
    public function onUserAnonymized(UserAnonymized $event): void
    {
        Message::query()->where('sender_user_id', $event->userId)->each(function (Message $m) {
            $m->forceFill(['body' => ''])->save();
            $m->delete();
        });

        ConversationMember::query()->where('user_id', $event->userId)->whereNull('left_at')->update(['left_at' => now(), 'updated_at' => now()]);

        PrivateNote::withTrashed()->where('created_by_user_id', $event->userId)->each(function (PrivateNote $n) {
            $this->sharing->revokeAllFor('private_note', $n->id);
            $n->forceDelete();
        });
    }
}
