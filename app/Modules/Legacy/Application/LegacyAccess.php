<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\Will;
use App\Shared\Domain\DataClassification;

/**
 * Keputusan akses dokumen & wasiat (PRD §9, §16.2). Seluruhnya lewat Authorizer:
 *  - Dokumen sangat sensitif/privat dan semua wasiat: hanya pemilik (person) + penerima berbagi/akses darurat aktif.
 *    Dievaluasi dengan konteks PRIBADI agar pemilik tidak kehilangan dokumennya bila keluar dari rumah tangga.
 *  - Dokumen Shared/Restricted: anggota rumah tangga berizin documents.view.
 *  - Izin berakhiran .view dapat diperoleh lewat berbagi eksplisit; mengelola/menghapus/membagikan tidak pernah.
 */
final class LegacyAccess
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly MembershipLookup $memberships,
    ) {}

    public function documentContext(Document $document): ResourceContext
    {
        $classification = DataClassification::from($document->classification);
        if ($classification->isOwnerOnly() || $document->household_id === null) {
            return ResourceContext::personal('document', $document->id, $document->owner_person_id, $classification);
        }

        return ResourceContext::resource('document', $document->id, $document->household_id, $document->owner_person_id, $classification);
    }

    public function willContext(Will $will): ResourceContext
    {
        return ResourceContext::personal('will', $will->id, $will->owner_person_id, DataClassification::HighlySensitive);
    }

    public function isOwnerPerson(string $userId, string $ownerPersonId): bool
    {
        return $this->memberships->personIdForUser($userId) === $ownerPersonId;
    }

    public function canViewDocument(string $userId, Document $document): bool
    {
        return $this->authorizer->allows($userId, 'documents.view', $this->documentContext($document));
    }

    /** Ubah/unggah versi/hapus: pemilik (izin unggah) atau pengelola untuk dokumen bersama rumah tangga. */
    public function canManageDocument(string $userId, Document $document): bool
    {
        $permission = $this->isOwnerPerson($userId, $document->owner_person_id) ? 'documents.upload' : 'documents.manage';

        return $this->authorizer->allows($userId, $permission, $this->documentContext($document));
    }

    public function canViewWill(string $userId, Will $will): bool
    {
        return $this->authorizer->allows($userId, 'will.view', $this->willContext($will));
    }

    public function canManageWill(string $userId, Will $will): bool
    {
        return $this->isOwnerPerson($userId, $will->owner_person_id)
            && $this->authorizer->allows($userId, 'will.manage', $this->willContext($will));
    }

    /**
     * Anti-IDOR lintas rumah tangga aktif: resource milik rumah tangga lain tempat pengguna juga anggota harus
     * dibuka dengan berpindah rumah tangga. Penerima berbagi (bukan anggota) tidak terikat rumah tangga aktif.
     */
    public function householdScopeAdmits(string $userId, ?string $resourceHouseholdId, ?string $currentHouseholdId): bool
    {
        if ($resourceHouseholdId === null || $resourceHouseholdId === $currentHouseholdId) {
            return true;
        }

        return $this->memberships->roleKeyFor($userId, $resourceHouseholdId) === null;
    }
}
