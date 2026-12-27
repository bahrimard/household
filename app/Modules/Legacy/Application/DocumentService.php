<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Legacy\Infrastructure\EncryptedFileStorage;
use App\Modules\Legacy\Infrastructure\FileInspector;
use App\Modules\Legacy\Infrastructure\SafeNotifier;
use App\Modules\Legacy\Infrastructure\SharingLedger;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\DocumentVersion;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dokumen penting (PRD §9.4, §16.2): versi imutable, berkas terenkripsi di disk, unduh hanya lewat
 * pintu berotorisasi yang mencatat audit. Dokumen bertanda legacy_shareable ikut dibagikan lewat akses darurat.
 */
final class DocumentService
{
    public const CATEGORIES = ['identity', 'legal', 'financial', 'medical', 'legacy', 'other'];

    /** Label tampilan (Bahasa Indonesia) untuk tiap kategori; kunci harus sama dengan CATEGORIES. */
    public const CATEGORY_LABELS = [
        'identity' => 'Identitas', 'legal' => 'Hukum', 'financial' => 'Keuangan',
        'medical' => 'Medis', 'legacy' => 'Warisan', 'other' => 'Lainnya',
    ];

    public const CLASSIFICATIONS = ['shared', 'restricted', 'private', 'highly_sensitive'];

    public const MAX_SHARE_DAYS = 365;

    public function __construct(
        private readonly LegacyAccess $access,
        private readonly Authorizer $authorizer,
        private readonly MembershipLookup $memberships,
        private readonly UserDirectory $users,
        private readonly SharingPolicies $sharing,
        private readonly SharingLedger $ledger,
        private readonly EncryptedFileStorage $storage,
        private readonly FileInspector $inspector,
        private readonly EmergencyAccessService $emergency,
        private readonly Auditor $auditor,
        private readonly SafeNotifier $notifier,
    ) {}

    /**
     * @param  array{title: string, category: string, classification?: string, legacy_shareable?: bool, change_note?: string|null}  $meta
     */
    public function create(string $userId, ?string $householdId, array $meta, UploadedFile $file): Document
    {
        $personId = $this->memberships->personIdForUser($userId);
        if ($personId === null) {
            throw new DomainRuleViolation('Akun Anda belum memiliki identitas person.');
        }
        if ($householdId === null) {
            $this->authorizer->authorize($userId, 'documents.upload');
        } else {
            $this->authorizer->authorize($userId, 'documents.upload', ResourceContext::household($householdId));
        }
        $classification = (string) ($meta['classification'] ?? 'highly_sensitive');
        $this->validateMeta($meta['title'], $meta['category'], $classification, $householdId);

        $document = Document::query()->create([
            'household_id' => $householdId,
            'owner_person_id' => $personId,
            'created_by_user_id' => $userId,
            'title' => trim($meta['title']),
            'category' => $meta['category'],
            'classification' => $classification,
            'legacy_shareable' => (bool) ($meta['legacy_shareable'] ?? false),
        ]);

        try {
            $this->storeVersion($document, $userId, $file, $meta['change_note'] ?? null);
        } catch (Throwable $e) {
            Document::query()->whereKey($document->id)->forceDelete();
            throw $e;
        }
        $this->auditor->record('document.created', $householdId, 'document', $document->id, ['category' => $document->category, 'classification' => $classification], $userId);

        return $document->refresh();
    }

    public function addVersion(Document $document, string $userId, UploadedFile $file, ?string $changeNote = null): DocumentVersion
    {
        $this->assertCanManage($userId, $document);
        $version = $this->storeVersion($document, $userId, $file, $changeNote);
        $this->auditor->record('document.version_added', $document->household_id, 'document', $document->id, ['version' => $version->version_number], $userId);

        return $version;
    }

    /** @param  array{title: string, category: string, classification?: string, legacy_shareable?: bool}  $meta */
    public function update(Document $document, string $userId, array $meta): Document
    {
        $this->assertCanManage($userId, $document);
        $classification = (string) ($meta['classification'] ?? $document->classification);
        $this->validateMeta($meta['title'], $meta['category'], $classification, $document->household_id);
        $shareable = (bool) ($meta['legacy_shareable'] ?? $document->legacy_shareable);
        $wasShareable = $document->legacy_shareable;

        $document->forceFill([
            'title' => trim($meta['title']), 'category' => $meta['category'],
            'classification' => $classification, 'legacy_shareable' => $shareable,
        ])->save();
        if ($wasShareable && ! $shareable) {
            $this->emergency->revokeGrantsForResource('document', $document->id);
        }
        $this->auditor->record('document.updated', $document->household_id, 'document', $document->id, [
            'classification' => $classification, 'legacy_shareable' => $shareable,
        ], $userId);

        return $document;
    }

    /** Hapus lunak dokumen; berkas terenkripsi dihapus dari disk, baris versi (imutable) tetap sebagai catatan. */
    public function delete(Document $document, string $userId): void
    {
        $this->assertCanManage($userId, $document);
        $paths = DocumentVersion::query()->where('document_id', $document->id)->pluck('storage_path')->all();

        DB::transaction(function () use ($document, $userId) {
            $this->sharing->revokeAllFor('document', $document->id);
            $document->delete();
            $this->auditor->record('document.deleted', $document->household_id, 'document', $document->id, [], $userId);
        });
        foreach ($paths as $path) {
            $this->storage->delete((string) $path);
        }
    }

    // ---- Unduh ----

    /**
     * Pintu tunggal unduh: otorisasi → audit file_access_logs → kembalikan versi. Penolakan juga dicatat.
     *
     * @throws AuthorizationException
     */
    public function openVersion(string $userId, Document $document, string $versionId): DocumentVersion
    {
        $version = DocumentVersion::query()->where('document_id', $document->id)->find($versionId);
        if (! $this->access->canViewDocument($userId, $document)) {
            $this->auditor->record('document.download_denied', $document->household_id, 'document', $document->id, [], $userId);
            $this->auditor->fileAccess('document_version', $version->id ?? $document->id, 'download_denied', $document->household_id, $userId);
            throw new AuthorizationException('Anda tidak memiliki akses ke dokumen ini.');
        }
        if ($version === null) {
            throw new DomainRuleViolation('Versi dokumen tidak ditemukan.');
        }

        $this->auditor->fileAccess('document_version', $version->id, 'download', $document->household_id, $userId);
        if (! $this->access->isOwnerPerson($userId, $document->owner_person_id)) {
            $this->emergency->recordRelease($userId, $document->owner_person_id, 'document', $document->id);
        }

        return $version;
    }

    /** @return \Generator<int, string> isi berkas terdekripsi, per potongan */
    public function contents(DocumentVersion $version): \Generator
    {
        return $this->storage->stream($version->storage_path, $version->chunk_count);
    }

    // ---- Berbagi ----

    public function share(Document $document, string $ownerUserId, string $granteeUserId, DateTimeImmutable $expiresAt): string
    {
        $this->assertOwner($ownerUserId, $document);
        $now = CarbonImmutable::now();
        if ($expiresAt < $now->addMinutes(15) || $expiresAt > $now->addDays(self::MAX_SHARE_DAYS)) {
            throw new DomainRuleViolation('Masa berlaku berbagi antara 15 menit dan '.self::MAX_SHARE_DAYS.' hari.', 'expires_at');
        }
        if ($granteeUserId === $ownerUserId) {
            throw new DomainRuleViolation('Tidak dapat berbagi dengan diri sendiri.', 'user_id');
        }
        if ($this->users->find($granteeUserId)?->isActive() !== true) {
            throw new DomainRuleViolation('Penerima tidak ditemukan.', 'user_id');
        }
        if (array_intersect($this->memberships->activeHouseholdIdsForUser($ownerUserId), $this->memberships->activeHouseholdIdsForUser($granteeUserId)) === []) {
            throw new DomainRuleViolation('Dokumen hanya dapat dibagikan kepada orang yang berbagi rumah tangga dengan Anda.', 'user_id');
        }

        $policyId = $this->sharing->share(
            'document', $document->id, 'user', $granteeUserId, 'view',
            $document->owner_person_id, $document->household_id, $ownerUserId, CarbonImmutable::instance($expiresAt),
        );
        $this->notifier->notify($granteeUserId, 'documents.shared', 'Dokumen dibagikan kepada Anda', 'Sebuah dokumen dibagikan sementara kepada Anda.', ['document_id' => $document->id], $document->household_id, '/documents/'.$document->id);

        return $policyId;
    }

    public function revokeShare(Document $document, string $ownerUserId, string $policyId): void
    {
        $this->assertOwner($ownerUserId, $document);
        $ids = array_map(fn ($row) => (string) $row->id, $this->ledger->activeFor('document', $document->id));
        if (! in_array($policyId, $ids, true)) {
            throw new DomainRuleViolation('Berbagi tidak ditemukan.');
        }
        $this->sharing->revoke($policyId, $ownerUserId);
    }

    /** @return list<object{id: string, grantee_id: string, permission: string, expires_at: ?string, created_at: string}> */
    public function activeShares(Document $document, string $ownerUserId): array
    {
        $this->assertOwner($ownerUserId, $document);

        return $this->ledger->activeFor('document', $document->id);
    }

    // ---- Daftar ----

    /**
     * Dokumen yang boleh dilihat pengguna: milik sendiri, bersama rumah tangga aktif, atau dibagikan kepadanya.
     * Setiap baris disaring ulang oleh Authorizer.
     *
     * @return Collection<int, Document>
     */
    public function visibleTo(string $userId, ?string $currentHouseholdId): Collection
    {
        $personId = $this->memberships->personIdForUser($userId);
        $shared = $this->ledger->resourceIdsSharedWithUser('document', $userId);

        $query = Document::query()->where(function ($q) use ($personId, $currentHouseholdId, $shared) {
            if ($personId !== null) {
                $q->orWhere('owner_person_id', $personId);
            }
            if ($currentHouseholdId !== null) {
                $q->orWhere('household_id', $currentHouseholdId);
            }
            if ($shared !== []) {
                $q->orWhereIn('id', $shared);
            }
        });

        return $query->orderBy('title')->limit(300)->get()
            ->filter(fn (Document $d) => $this->access->householdScopeAdmits($userId, $d->household_id, $currentHouseholdId) && $this->access->canViewDocument($userId, $d))
            ->values();
    }

    // ---- Internal ----

    private function storeVersion(Document $document, string $userId, UploadedFile $file, ?string $changeNote): DocumentVersion
    {
        $info = $this->inspector->inspect($file);
        $path = 'legacy/documents/'.Str::uuid()->toString().'.enc';
        $stored = $this->storage->put($path, (string) $file->getRealPath());

        try {
            return DB::transaction(function () use ($document, $userId, $file, $changeNote, $info, $path, $stored) {
                // Kunci baris dokumen agar nomor versi tidak balapan.
                Document::query()->whereKey($document->id)->lockForUpdate()->first();
                $next = (int) DocumentVersion::query()->where('document_id', $document->id)->max('version_number') + 1;

                $version = DocumentVersion::query()->create([
                    'document_id' => $document->id,
                    'version_number' => $next,
                    'storage_path' => $path,
                    'original_name' => $this->safeName($file->getClientOriginalName()),
                    'mime' => $info['mime'],
                    'size_bytes' => $stored['size'],
                    'sha256' => $stored['sha256'],
                    'chunk_count' => $stored['chunks'],
                    'change_note' => $changeNote !== null && trim($changeNote) !== '' ? mb_substr(trim($changeNote), 0, 500) : null,
                    'uploaded_by_user_id' => $userId,
                ]);
                Document::query()->whereKey($document->id)->update(['current_version_id' => $version->id, 'updated_at' => now()]);

                return $version;
            });
        } catch (Throwable $e) {
            $this->storage->delete($path);
            throw $e;
        }
    }

    private function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';

        return mb_substr($name === '' ? 'dokumen' : $name, 0, 200);
    }

    private function validateMeta(string $title, string $category, string $classification, ?string $householdId): void
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 200) {
            throw new DomainRuleViolation('Judul wajib diisi (maks. 200 karakter).', 'title');
        }
        if (! in_array($category, self::CATEGORIES, true)) {
            throw new DomainRuleViolation('Kategori tidak valid.', 'category');
        }
        if (! in_array($classification, self::CLASSIFICATIONS, true)) {
            throw new DomainRuleViolation('Klasifikasi tidak valid.', 'classification');
        }
        if ($householdId === null && ! DataClassification::from($classification)->isOwnerOnly()) {
            throw new DomainRuleViolation('Dokumen tanpa rumah tangga harus berklasifikasi pribadi atau sangat sensitif.', 'classification');
        }
    }

    private function assertCanManage(string $userId, Document $document): void
    {
        if (! $this->access->canManageDocument($userId, $document)) {
            throw new AuthorizationException('Anda tidak boleh mengelola dokumen ini.');
        }
    }

    private function assertOwner(string $userId, Document $document): void
    {
        if (! $this->access->isOwnerPerson($userId, $document->owner_person_id) || ! $this->access->canManageDocument($userId, $document)) {
            throw new AuthorizationException('Hanya pemilik yang dapat membagikan dokumen.');
        }
    }
}
