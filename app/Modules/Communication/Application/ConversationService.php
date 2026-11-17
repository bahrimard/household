<?php

declare(strict_types=1);

namespace App\Modules\Communication\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Communication\Infrastructure\SafeNotifier;
use App\Modules\Communication\Models\Conversation;
use App\Modules\Communication\Models\ConversationMember;
use App\Modules\Communication\Models\Message;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Membuat percakapan dan mengelola keanggotaan EKSPLISIT (PRD §8.1). */
final class ConversationService
{
    public function __construct(
        private readonly MembershipLookup $memberships,
        private readonly PersonDirectory $people,
        private readonly UserDirectory $users,
        private readonly ConversationAccess $access,
        private readonly ChildPolicyService $childPolicies,
        private readonly SafeNotifier $notifier,
        private readonly Auditor $auditor,
    ) {}

    /** Percakapan bersama seluruh anggota rumah tangga; dibuat bila belum ada dan disinkronkan dengan keanggotaan terkini. */
    public function ensureHouseholdConversation(string $householdId): Conversation
    {
        $conversation = Conversation::query()->where('household_id', $householdId)->where('type', 'household')->first();
        if ($conversation === null) {
            $conversation = Conversation::query()->firstOrCreate(
                ['household_id' => $householdId, 'type' => 'household'],
                ['title' => 'Obrolan Keluarga'],
            );
        }
        $this->syncHouseholdMembers($conversation);

        return $conversation;
    }

    /** Anggota aktif rumah tangga → anggota aktif percakapan; yang sudah keluar ditandai left_at. */
    public function syncHouseholdMembers(Conversation $conversation): void
    {
        if ($conversation->household_id === null) {
            return;
        }
        $active = $this->people->memberUserIds($conversation->household_id);

        DB::transaction(function () use ($conversation, $active) {
            $current = ConversationMember::query()->where('conversation_id', $conversation->id)->whereNull('left_at')->pluck('user_id')->map(fn ($v) => (string) $v)->all();

            foreach (array_diff($active, $current) as $userId) {
                $this->insertMember($conversation->id, $userId, 'member');
            }
            $gone = array_diff($current, $active);
            if ($gone !== []) {
                ConversationMember::query()->where('conversation_id', $conversation->id)->whereNull('left_at')
                    ->whereIn('user_id', $gone)->update(['left_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    /** Dipanggil saat anggota dikeluarkan dari rumah tangga: ia keluar dari SEMUA percakapan rumah tangga itu. */
    public function removeUserFromHousehold(string $householdId, string $userId): void
    {
        $ids = Conversation::query()->where('household_id', $householdId)->pluck('id');
        ConversationMember::query()->whereIn('conversation_id', $ids)->where('user_id', $userId)->whereNull('left_at')
            ->update(['left_at' => now(), 'updated_at' => now()]);
    }

    public function createDirect(string $creatorUserId, string $otherUserId, string $householdId): Conversation
    {
        if ($creatorUserId === $otherUserId) {
            throw new DomainRuleViolation('Pilih orang lain untuk memulai percakapan.', 'user_id');
        }
        $this->assertActiveMembers($householdId, [$creatorUserId, $otherUserId]);
        if (! $this->childPolicies->participantsAllowed($householdId, [$creatorUserId, $otherUserId])) {
            throw new DomainRuleViolation('Kebijakan obrolan anak tidak mengizinkan percakapan ini.', 'user_id');
        }

        $existing = Conversation::query()->where('household_id', $householdId)->where('type', 'direct')
            ->whereIn('id', ConversationMember::query()->select('conversation_id')->where('user_id', $creatorUserId)->whereNull('left_at'))
            ->whereIn('id', ConversationMember::query()->select('conversation_id')->where('user_id', $otherUserId)->whereNull('left_at'))
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $conversation = DB::transaction(function () use ($creatorUserId, $otherUserId, $householdId) {
            $conversation = Conversation::query()->create([
                'household_id' => $householdId, 'type' => 'direct', 'created_by_user_id' => $creatorUserId,
            ]);
            $this->insertMember($conversation->id, $creatorUserId, 'member');
            $this->insertMember($conversation->id, $otherUserId, 'member');
            $this->auditor->record('chat.conversation_created', $householdId, 'conversation', $conversation->id, ['type' => 'direct'], $creatorUserId);

            return $conversation;
        });

        $this->notifier->notify($otherUserId, 'chat.added', 'Percakapan baru', 'Seseorang memulai percakapan dengan Anda.', ['conversation_id' => $conversation->id], $householdId, '/chat/'.$conversation->id);

        return $conversation;
    }

    /** @param  list<string>  $memberUserIds  anggota selain pembuat */
    public function createGroup(string $creatorUserId, string $householdId, string $title, array $memberUserIds): Conversation
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 150) {
            throw new DomainRuleViolation('Judul grup wajib diisi (maks. 150 karakter).', 'title');
        }
        $members = array_values(array_unique(array_diff($memberUserIds, [$creatorUserId])));
        if ($members === []) {
            throw new DomainRuleViolation('Pilih sedikitnya satu anggota grup.', 'members');
        }
        $all = [$creatorUserId, ...$members];
        $this->assertActiveMembers($householdId, $all);
        if (! $this->childPolicies->participantsAllowed($householdId, $all)) {
            throw new DomainRuleViolation('Kebijakan obrolan anak tidak mengizinkan grup ini (anak hanya boleh bersama wali).', 'members');
        }

        $conversation = DB::transaction(function () use ($creatorUserId, $householdId, $title, $members) {
            $conversation = Conversation::query()->create([
                'household_id' => $householdId, 'type' => 'group', 'title' => $title, 'created_by_user_id' => $creatorUserId,
            ]);
            $this->insertMember($conversation->id, $creatorUserId, 'admin');
            foreach ($members as $uid) {
                $this->insertMember($conversation->id, $uid, 'member');
            }
            $this->auditor->record('chat.conversation_created', $householdId, 'conversation', $conversation->id, ['type' => 'group', 'members' => count($members) + 1], $creatorUserId);

            return $conversation;
        });

        foreach ($members as $uid) {
            $this->notifier->notify($uid, 'chat.added', 'Ditambahkan ke grup', 'Anda ditambahkan ke sebuah grup obrolan.', ['conversation_id' => $conversation->id], $householdId, '/chat/'.$conversation->id);
        }

        return $conversation;
    }

    public function addMember(string $actorUserId, Conversation $conversation, string $newUserId): void
    {
        $this->access->assert($actorUserId, $conversation);
        if ($conversation->type !== 'group') {
            throw new DomainRuleViolation('Anggota hanya dapat ditambahkan manual ke grup.');
        }
        $isAdmin = ConversationMember::query()->where('conversation_id', $conversation->id)->where('user_id', $actorUserId)->whereNull('left_at')->where('role', 'admin')->exists();
        if (! $isAdmin) {
            throw new AuthorizationException('Hanya admin grup yang dapat menambah anggota.');
        }
        $householdId = (string) $conversation->household_id;
        $this->assertActiveMembers($householdId, [$newUserId]);

        $existing = $this->access->activeMemberUserIds($conversation->id);
        if (in_array($newUserId, $existing, true)) {
            throw new DomainRuleViolation('Orang ini sudah menjadi anggota grup.', 'user_id');
        }
        if (! $this->childPolicies->participantsAllowed($householdId, [...$existing, $newUserId])) {
            throw new DomainRuleViolation('Kebijakan obrolan anak tidak mengizinkan penambahan ini.', 'user_id');
        }

        $this->insertMember($conversation->id, $newUserId, 'member');
        $this->auditor->record('chat.member_added', $householdId, 'conversation', $conversation->id, ['user_id' => $newUserId], $actorUserId);
        $this->notifier->notify($newUserId, 'chat.added', 'Ditambahkan ke grup', 'Anda ditambahkan ke sebuah grup obrolan.', ['conversation_id' => $conversation->id], $householdId, '/chat/'.$conversation->id);
    }

    public function leave(string $userId, Conversation $conversation): void
    {
        if ($conversation->type !== 'group') {
            throw new DomainRuleViolation('Hanya grup yang dapat ditinggalkan.');
        }
        $updated = ConversationMember::query()->where('conversation_id', $conversation->id)->where('user_id', $userId)->whereNull('left_at')
            ->update(['left_at' => now(), 'updated_at' => now()]);
        if ($updated > 0) {
            $this->auditor->record('chat.member_left', $conversation->household_id, 'conversation', $conversation->id, [], $userId);
        }
    }

    /** @param  list<string>  $userIds */
    private function assertActiveMembers(string $householdId, array $userIds): void
    {
        foreach ($userIds as $uid) {
            if ($this->users->find($uid)?->isActive() !== true || $this->memberships->roleKeyFor($uid, $householdId) === null) {
                throw new DomainRuleViolation('Semua peserta harus anggota aktif rumah tangga ini.', 'members');
            }
        }
    }

    private function insertMember(string $conversationId, string $userId, string $role): void
    {
        // Pesan lama sebelum bergabung dianggap sudah "dibaca" (tidak dihitung belum dibaca).
        $latest = Message::withTrashed()->where('conversation_id', $conversationId)->orderByDesc('id')->value('id');
        ConversationMember::query()->create([
            'conversation_id' => $conversationId, 'user_id' => $userId, 'role' => $role, 'joined_at' => now(),
            'last_read_message_id' => $latest,
        ]);
    }
}
