<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Legacy\Domain\BeneficiaryRules;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\DocumentVersion;
use App\Modules\Legacy\Models\Will;
use App\Modules\Legacy\Models\WillBeneficiary;
use App\Modules\Legacy\Models\WillVersion;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pencatatan wasiat (PRD §9.2). Catatan ini bukan wasiat yang sah secara hukum: keabsahan, saksi, dan
 * pelaksanaan mengikuti hukum yurisdiksi. Versi wasiat tersegel dan imutable (trigger DB); mengubah isi = versi baru.
 */
final class WillService
{
    public function __construct(
        private readonly LegacyAccess $access,
        private readonly Authorizer $authorizer,
        private readonly MembershipLookup $memberships,
        private readonly SharingPolicies $sharing,
        private readonly EmergencyAccessService $emergency,
        private readonly Auditor $auditor,
    ) {}

    /**
     * @param  array{content: string, change_note?: string|null, document_date?: string|null, document_version_id?: string|null, beneficiaries?: list<array{name?: string|null, person_id?: string|null, share_percent?: string|null, share_description?: string|null, notes?: string|null}>}  $first
     */
    public function create(string $userId, ?string $householdId, string $title, array $first, bool $legacyShareable = false): Will
    {
        $personId = $this->memberships->personIdForUser($userId);
        if ($personId === null) {
            throw new DomainRuleViolation('Akun Anda belum memiliki identitas person.');
        }
        // will.manage hanya untuk peran owner rumah tangga (PRD §2.2); tanpa rumah tangga = catatan pribadi.
        if ($householdId !== null) {
            $this->authorizer->authorize($userId, 'will.manage', ResourceContext::household($householdId));
        } else {
            $this->authorizer->authorize($userId, 'will.manage');
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 200) {
            throw new DomainRuleViolation('Judul wajib diisi (maks. 200 karakter).', 'title');
        }

        return DB::transaction(function () use ($userId, $householdId, $personId, $title, $first, $legacyShareable) {
            $will = Will::query()->create([
                'owner_person_id' => $personId, 'household_id' => $householdId, 'created_by_user_id' => $userId,
                'title' => $title, 'status' => 'draft', 'legacy_shareable' => $legacyShareable,
            ]);
            $this->insertVersion($will, $userId, $first);
            $this->auditor->record('will.created', $householdId, 'will', $will->id, [], $userId);

            return $will->refresh();
        });
    }

    /**
     * Versi baru (versi lama tidak berubah).
     *
     * @param  array{content: string, change_note?: string|null, document_date?: string|null, document_version_id?: string|null, beneficiaries?: list<array<string, mixed>>}  $data
     */
    public function addVersion(Will $will, string $userId, array $data): WillVersion
    {
        $this->assertManage($userId, $will);
        if ($will->status === 'revoked') {
            throw new DomainRuleViolation('Wasiat yang dicabut tidak dapat diberi versi baru.');
        }

        return DB::transaction(function () use ($will, $userId, $data) {
            Will::query()->whereKey($will->id)->lockForUpdate()->first();
            $version = $this->insertVersion($will, $userId, $data);
            $this->auditor->record('will.version_added', $will->household_id, 'will', $will->id, ['version' => $version->version_number], $userId);

            return $version;
        });
    }

    public function activate(Will $will, string $userId): void
    {
        $this->assertManage($userId, $will);
        if ($will->status !== 'draft') {
            throw new DomainRuleViolation('Hanya wasiat berstatus draf yang dapat diaktifkan.');
        }
        if ($will->current_version_id === null) {
            throw new DomainRuleViolation('Wasiat belum memiliki versi.');
        }
        $will->forceFill(['status' => 'active'])->save();
        $this->auditor->record('will.activated', $will->household_id, 'will', $will->id, [], $userId);
    }

    /** Status dicabut bersifat final; semua berbagi/akses darurat atas wasiat ini dicabut. */
    public function revoke(Will $will, string $userId): void
    {
        $this->assertManage($userId, $will);
        if ($will->status === 'revoked') {
            throw new DomainRuleViolation('Wasiat sudah dicabut.');
        }
        DB::transaction(function () use ($will, $userId) {
            $will->forceFill(['status' => 'revoked'])->save();
            $this->emergency->revokeGrantsForResource('will', $will->id);
            $this->sharing->revokeAllFor('will', $will->id);
            $this->auditor->record('will.revoked', $will->household_id, 'will', $will->id, [], $userId);
        });
    }

    public function setLegacyShareable(Will $will, string $userId, bool $shareable): void
    {
        $this->assertManage($userId, $will);
        $was = $will->legacy_shareable;
        $will->forceFill(['legacy_shareable' => $shareable])->save();
        if ($was && ! $shareable) {
            $this->emergency->revokeGrantsForResource('will', $will->id);
        }
        $this->auditor->record('will.legacy_shareable_changed', $will->household_id, 'will', $will->id, ['value' => $shareable], $userId);
    }

    /** Catat bahwa isi wasiat dibuka (pemilik atau penerima akses darurat). Panggil TEPAT sebelum menampilkan isi. */
    public function recordView(Will $will, string $userId): void
    {
        $owner = $this->access->isOwnerPerson($userId, $will->owner_person_id);
        $this->auditor->record('will.viewed', $will->household_id, 'will', $will->id, ['via' => $owner ? 'owner' : 'share'], $userId);
        if (! $owner) {
            $this->emergency->recordRelease($userId, $will->owner_person_id, 'will', $will->id);
        }
    }

    /** @return Collection<int, Will> wasiat milik pengguna atau dibagikan kepadanya (akses darurat) */
    public function visibleTo(string $userId, array $sharedIds): Collection
    {
        $personId = $this->memberships->personIdForUser($userId);

        return Will::query()->where(function ($q) use ($personId, $sharedIds) {
            if ($personId !== null) {
                $q->orWhere('owner_person_id', $personId);
            }
            if ($sharedIds !== []) {
                $q->orWhereIn('id', $sharedIds);
            }
        })->orderByDesc('updated_at')->limit(100)->get()
            ->filter(fn (Will $w) => $this->access->canViewWill($userId, $w))->values();
    }

    // ---- Internal ----

    /** @param  array<string, mixed>  $data */
    private function insertVersion(Will $will, string $userId, array $data): WillVersion
    {
        $content = trim((string) ($data['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > 50000) {
            throw new DomainRuleViolation('Isi wasiat wajib diisi (maks. 50.000 karakter).', 'content');
        }
        $documentDate = $data['document_date'] ?? null;
        if ($documentDate !== null && $documentDate !== '' && strtotime((string) $documentDate) === false) {
            throw new DomainRuleViolation('Tanggal dokumen tidak valid.', 'document_date');
        }

        $beneficiaries = array_values(array_filter((array) ($data['beneficiaries'] ?? []), fn ($b) => is_array($b) && (trim((string) ($b['name'] ?? '')) !== '' || ! empty($b['person_id']))));
        BeneficiaryRules::assertTotal(array_map(fn ($b) => isset($b['share_percent']) ? (string) $b['share_percent'] : null, $beneficiaries));

        $documentVersionId = $data['document_version_id'] ?? null;
        if ($documentVersionId !== null && $documentVersionId !== '') {
            $this->assertOwnDocumentVersion($will, (string) $documentVersionId);
        } else {
            $documentVersionId = null;
        }

        $next = (int) WillVersion::query()->where('will_id', $will->id)->max('version_number') + 1;
        $version = WillVersion::query()->create([
            'will_id' => $will->id,
            'version_number' => $next,
            'content' => $content,
            'change_note' => ! empty($data['change_note']) ? mb_substr(trim((string) $data['change_note']), 0, 500) : null,
            'document_date' => $documentDate === '' ? null : $documentDate,
            'document_version_id' => $documentVersionId,
            'created_by_user_id' => $userId,
            'sealed_at' => now(),
        ]);

        foreach ($beneficiaries as $b) {
            $name = trim((string) ($b['name'] ?? ''));
            $personId = ! empty($b['person_id']) ? (string) $b['person_id'] : null;
            if ($name === '') {
                $name = 'Penerima manfaat';
            }
            WillBeneficiary::query()->create([
                'will_version_id' => $version->id,
                'person_id' => $personId,
                'name' => mb_substr($name, 0, 200),
                'share_percent' => isset($b['share_percent']) && $b['share_percent'] !== '' ? (string) $b['share_percent'] : null,
                'share_description' => ! empty($b['share_description']) ? mb_substr((string) $b['share_description'], 0, 500) : null,
                'notes' => ! empty($b['notes']) ? mb_substr((string) $b['notes'], 0, 2000) : null,
            ]);
        }

        Will::query()->whereKey($will->id)->update(['current_version_id' => $version->id, 'updated_at' => now()]);

        return $version;
    }

    /** Berkas pendukung harus versi dokumen milik pemilik wasiat yang sama (cegah menautkan dokumen orang lain). */
    private function assertOwnDocumentVersion(Will $will, string $documentVersionId): void
    {
        $docId = DocumentVersion::query()->whereKey($documentVersionId)->value('document_id');
        $ownsIt = $docId !== null && Document::query()->whereKey($docId)->where('owner_person_id', $will->owner_person_id)->exists();
        if (! $ownsIt) {
            throw new DomainRuleViolation('Dokumen pendukung tidak ditemukan.', 'document_version_id');
        }
    }

    private function assertManage(string $userId, Will $will): void
    {
        if (! $this->access->canManageWill($userId, $will)) {
            throw new AuthorizationException('Hanya pemilik yang dapat mengelola wasiat ini.');
        }
    }
}
