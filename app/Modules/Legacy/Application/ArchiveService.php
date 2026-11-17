<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Application;

use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Legacy\Domain\EmergencyAccessRules as Rules;
use App\Modules\Legacy\Infrastructure\SharingLedger;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\EmergencyAccessRequest;
use App\Modules\Legacy\Models\Will;

/**
 * Arsip warisan keluarga (PRD §9.4): tampilan terkurasi dokumen & wasiat bertanda legacy_shareable.
 * Hanya metadata (judul, kategori, pemilik, tanggal); isi tetap lewat pintu unduh/lihat yang berotorisasi.
 * Pemilik melihat miliknya; penerima hanya yang saat ini dibagikan kepadanya (akses darurat aktif atau berbagi).
 */
final class ArchiveService
{
    public function __construct(
        private readonly LegacyAccess $access,
        private readonly MembershipLookup $memberships,
        private readonly PersonDirectory $people,
        private readonly SharingLedger $ledger,
    ) {}

    /**
     * @return array{mine: list<array<string, mixed>>, shared: list<array<string, mixed>>}
     */
    public function forUser(string $userId): array
    {
        $personId = $this->memberships->personIdForUser($userId);

        $mine = [];
        if ($personId !== null) {
            foreach (Document::query()->where('owner_person_id', $personId)->where('legacy_shareable', true)->orderBy('title')->get() as $d) {
                $mine[] = $this->docRow($d, 'Saya');
            }
            foreach (Will::query()->where('owner_person_id', $personId)->where('legacy_shareable', true)->where('status', '<>', 'revoked')->orderBy('title')->get() as $w) {
                $mine[] = $this->willRow($w, 'Saya');
            }
        }

        $shared = [];
        $docIds = $this->ledger->resourceIdsSharedWithUser('document', $userId);
        if ($docIds !== []) {
            $docs = Document::query()->whereIn('id', $docIds)->where('legacy_shareable', true)->get();
            $owners = $this->people->findMany($docs->pluck('owner_person_id')->unique()->values()->all());
            foreach ($docs as $d) {
                if ($this->access->canViewDocument($userId, $d)) {
                    $shared[] = $this->docRow($d, isset($owners[$d->owner_person_id]) ? $owners[$d->owner_person_id]->fullName : 'Pemilik');
                }
            }
        }
        $willIds = $this->ledger->resourceIdsSharedWithUser('will', $userId);
        if ($willIds !== []) {
            $wills = Will::query()->whereIn('id', $willIds)->where('legacy_shareable', true)->get();
            $owners = $this->people->findMany($wills->pluck('owner_person_id')->unique()->values()->all());
            foreach ($wills as $w) {
                if ($this->access->canViewWill($userId, $w)) {
                    $shared[] = $this->willRow($w, isset($owners[$w->owner_person_id]) ? $owners[$w->owner_person_id]->fullName : 'Pemilik');
                }
            }
        }

        return ['mine' => $mine, 'shared' => $shared];
    }

    /** @return list<EmergencyAccessRequest> akses darurat aktif milik pengguna sebagai penerima */
    public function activeGrantsFor(string $userId): array
    {
        return EmergencyAccessRequest::query()->where('requester_user_id', $userId)->where('status', Rules::APPROVED)
            ->where('access_expires_at', '>', now())->get()->all();
    }

    /** @return array<string, mixed> */
    private function docRow(Document $d, string $owner): array
    {
        return ['type' => 'document', 'id' => $d->id, 'title' => $d->title, 'category' => $d->category, 'owner' => $owner, 'updated_at' => $d->updated_at];
    }

    /** @return array<string, mixed> */
    private function willRow(Will $w, string $owner): array
    {
        return ['type' => 'will', 'id' => $w->id, 'title' => $w->title, 'category' => 'wasiat', 'owner' => $owner, 'updated_at' => $w->updated_at];
    }
}
