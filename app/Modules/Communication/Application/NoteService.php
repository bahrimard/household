<?php

declare(strict_types=1);

namespace App\Modules\Communication\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Communication\Domain\NoteRules;
use App\Modules\Communication\Infrastructure\SafeNotifier;
use App\Modules\Communication\Infrastructure\SharingLedger;
use App\Modules\Communication\Models\PrivateNote;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Catatan rahasia (PRD §8.2). Aturan utama:
 *  - Otorisasi memakai konteks PRIBADI (tanpa rumah tangga): hanya pemilik (person) atau penerima berbagi eksplisit;
 *    peran owner/admin rumah tangga tidak memberi akses. Pemilik juga tidak kehilangan catatannya bila keluar dari rumah tangga.
 *  - Judul & isi terenkripsi; baru didekripsi setelah otorisasi lulus (atribut dibaca malas).
 *  - Setiap akses lihat dicatat di audit tanpa isi.
 *  - Berbagi selalu sementara (kedaluwarsa wajib) dan dapat dicabut.
 */
final class NoteService
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly SharingPolicies $sharing,
        private readonly SharingLedger $ledger,
        private readonly MembershipLookup $memberships,
        private readonly UserDirectory $users,
        private readonly Auditor $auditor,
        private readonly SafeNotifier $notifier,
    ) {}

    public function context(PrivateNote $note): ResourceContext
    {
        return ResourceContext::personal('private_note', $note->id, $note->owner_person_id, DataClassification::from($note->classification));
    }

    public function isOwner(string $userId, PrivateNote $note): bool
    {
        return $this->memberships->personIdForUser($userId) === $note->owner_person_id
            && $this->authorizer->allows($userId, 'notes.use', $this->context($note));
    }

    /** Pemilik atau penerima berbagi aktif. */
    public function canRead(string $userId, PrivateNote $note): bool
    {
        return $this->authorizer->allows($userId, 'notes.view', $this->context($note));
    }

    /**
     * @param  array{title: string, body: string, classification?: string, pinned?: bool}  $data
     */
    public function create(string $userId, ?string $householdId, array $data, ?string $passcode = null): PrivateNote
    {
        $personId = $this->memberships->personIdForUser($userId);
        if ($personId === null) {
            throw new DomainRuleViolation('Akun Anda belum memiliki identitas person.');
        }
        if ($householdId !== null && $this->memberships->roleKeyFor($userId, $householdId) === null) {
            throw new AuthorizationException('Anda bukan anggota rumah tangga ini.');
        }
        $this->authorizer->authorize($userId, 'notes.use');
        $this->validate($data);
        if ($passcode !== null && $passcode !== '') {
            NoteRules::assertPasscode($passcode);
        }

        return DB::transaction(function () use ($userId, $personId, $householdId, $data, $passcode) {
            $note = PrivateNote::query()->create([
                'owner_person_id' => $personId,
                'household_id' => $householdId,
                'created_by_user_id' => $userId,
                'title' => trim($data['title']),
                'body' => $data['body'],
                'classification' => $data['classification'] ?? DataClassification::Private->value,
                'pinned' => (bool) ($data['pinned'] ?? false),
                'passcode_hash' => ($passcode !== null && $passcode !== '') ? Hash::make($passcode) : null,
            ]);
            $this->auditor->record('note.created', $householdId, 'private_note', $note->id, ['passcode' => $note->hasPasscode()], $userId);

            return $note;
        });
    }

    /**
     * @param  array{title: string, body: string, classification?: string}  $data
     */
    public function update(PrivateNote $note, string $userId, array $data, ?string $newPasscode = null, bool $removePasscode = false): PrivateNote
    {
        $this->assertOwner($userId, $note);
        $this->validate($data);
        if ($newPasscode !== null && $newPasscode !== '') {
            NoteRules::assertPasscode($newPasscode);
        }

        $attrs = ['title' => trim($data['title']), 'body' => $data['body']];
        if (isset($data['classification'])) {
            $attrs['classification'] = $data['classification'];
        }
        if ($newPasscode !== null && $newPasscode !== '') {
            $attrs['passcode_hash'] = Hash::make($newPasscode);
        } elseif ($removePasscode) {
            $attrs['passcode_hash'] = null;
        }

        $note->forceFill($attrs)->save();
        $this->auditor->record('note.updated', $note->household_id, 'private_note', $note->id, ['passcode' => $note->hasPasscode()], $userId);

        return $note;
    }

    public function togglePin(PrivateNote $note, string $userId): void
    {
        $this->assertOwner($userId, $note);
        $note->forceFill(['pinned' => ! $note->pinned])->save();
        $this->auditor->record('note.pin_toggled', $note->household_id, 'private_note', $note->id, ['pinned' => $note->pinned], $userId);
    }

    public function delete(PrivateNote $note, string $userId): void
    {
        $this->assertOwner($userId, $note);
        DB::transaction(function () use ($note, $userId) {
            $this->sharing->revokeAllFor('private_note', $note->id);
            $note->forceFill(['title' => '', 'body' => ''])->save();   // tidak menyisakan isi pada baris yang dihapus lunak
            $note->delete();
            $this->auditor->record('note.deleted', $note->household_id, 'private_note', $note->id, [], $userId);
        });
    }

    /** Verifikasi passcode kedua. Dibatasi 5 percobaan per 15 menit per catatan & pengguna. */
    public function unlock(PrivateNote $note, string $userId, string $passcode): bool
    {
        $this->assertOwner($userId, $note);
        if (! $note->hasPasscode()) {
            return true;
        }

        $key = 'note-unlock:'.$userId.':'.$note->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new DomainRuleViolation('Terlalu banyak percobaan. Coba lagi beberapa menit lagi.', 'passcode');
        }

        if (! Hash::check($passcode, (string) $note->passcode_hash)) {
            RateLimiter::hit($key, 900);
            $this->auditor->record('note.unlock_failed', $note->household_id, 'private_note', $note->id, [], $userId);

            return false;
        }

        RateLimiter::clear($key);
        $this->auditor->record('note.unlocked', $note->household_id, 'private_note', $note->id, [], $userId);

        return true;
    }

    /** Catat bahwa isi catatan dibuka. Dipanggil controller TEPAT sebelum merender isi. */
    public function recordView(PrivateNote $note, string $userId): void
    {
        $this->auditor->record('note.viewed', $note->household_id, 'private_note', $note->id, [
            'via' => $this->isOwner($userId, $note) ? 'owner' : 'share',
        ], $userId);
    }

    public function share(PrivateNote $note, string $ownerUserId, string $granteeUserId, DateTimeImmutable $expiresAt): string
    {
        $this->assertOwner($ownerUserId, $note);
        NoteRules::assertShareExpiry(CarbonImmutable::now(), $expiresAt);

        if ($granteeUserId === $ownerUserId) {
            throw new DomainRuleViolation('Tidak dapat berbagi dengan diri sendiri.', 'user_id');
        }
        if ($this->users->find($granteeUserId)?->isActive() !== true) {
            throw new DomainRuleViolation('Penerima tidak ditemukan.', 'user_id');
        }
        $common = array_intersect(
            $this->memberships->activeHouseholdIdsForUser($ownerUserId),
            $this->memberships->activeHouseholdIdsForUser($granteeUserId),
        );
        if ($common === []) {
            throw new DomainRuleViolation('Catatan hanya dapat dibagikan kepada orang yang berbagi rumah tangga dengan Anda.', 'user_id');
        }

        $policyId = $this->sharing->share(
            'private_note', $note->id, 'user', $granteeUserId, 'view',
            $note->owner_person_id, $note->household_id, $ownerUserId,
            CarbonImmutable::instance($expiresAt),
        );
        $this->notifier->notify($granteeUserId, 'notes.shared', 'Catatan dibagikan kepada Anda', 'Seseorang membagikan sebuah catatan sementara kepada Anda.', ['note_id' => $note->id], $note->household_id, '/notes/'.$note->id);

        return $policyId;
    }

    public function revokeShare(PrivateNote $note, string $ownerUserId, string $policyId): void
    {
        $this->assertOwner($ownerUserId, $note);
        $ids = array_map(fn ($row) => (string) $row->id, $this->ledger->activeFor('private_note', $note->id));
        if (! in_array($policyId, $ids, true)) {
            throw new DomainRuleViolation('Berbagi tidak ditemukan.');
        }
        $this->sharing->revoke($policyId, $ownerUserId);
    }

    /** @return list<object{id: string, grantee_id: string, permission: string, expires_at: ?string, created_at: string}> */
    public function activeShares(PrivateNote $note, string $ownerUserId): array
    {
        $this->assertOwner($ownerUserId, $note);

        return $this->ledger->activeFor('private_note', $note->id);
    }

    /** Catatan milik pengguna (judul didekripsi hanya untuk pemilik). @return Collection<int, PrivateNote> */
    public function ownedBy(string $userId): Collection
    {
        $personId = $this->memberships->personIdForUser($userId);
        if ($personId === null) {
            return new Collection;
        }

        return PrivateNote::query()->where('owner_person_id', $personId)
            ->orderByDesc('pinned')->orderByDesc('updated_at')->limit(300)->get()
            ->filter(fn (PrivateNote $n) => $this->isOwner($userId, $n))->values();
    }

    /** Catatan orang lain yang saat ini dibagikan kepada pengguna. @return Collection<int, PrivateNote> */
    public function sharedWith(string $userId): Collection
    {
        $ids = $this->ledger->resourceIdsSharedWithUser('private_note', $userId);
        if ($ids === []) {
            return new Collection;
        }

        return PrivateNote::query()->whereIn('id', $ids)->orderByDesc('updated_at')->get()
            ->filter(fn (PrivateNote $n) => $this->canRead($userId, $n))->values();
    }

    private function assertOwner(string $userId, PrivateNote $note): void
    {
        if (! $this->isOwner($userId, $note)) {
            throw new AuthorizationException('Hanya pemilik yang dapat melakukan aksi ini.');
        }
    }

    /** @param  array<string, mixed>  $data */
    private function validate(array $data): void
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            throw new DomainRuleViolation('Judul wajib diisi (maks. 200 karakter).', 'title');
        }
        if (mb_strlen((string) ($data['body'] ?? '')) > 20000) {
            throw new DomainRuleViolation('Isi catatan terlalu panjang (maks. 20.000 karakter).', 'body');
        }
        if (isset($data['classification']) && ! in_array($data['classification'], ['private', 'highly_sensitive'], true)) {
            throw new DomainRuleViolation('Klasifikasi tidak valid.', 'classification');
        }
    }
}
