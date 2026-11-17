<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Application;

use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Legacy\Infrastructure\EncryptedFileStorage;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\DocumentVersion;
use App\Modules\Legacy\Models\LegacyContact;
use App\Modules\Legacy\Models\Will;

/**
 * Akun dihapus (PRD §16.3): berkas dokumen dihapus dari disk, dokumen & wasiat dihapus lunak/dicabut, penunjukan dan
 * akses darurat ditutup. Baris versi (imutable, terenkripsi) dipertahankan sebagai catatan; isinya tidak lagi
 * dapat diakses siapa pun karena pemiliknya tidak ada.
 * Identifikasi memakai created_by_user_id/contact_user_id (bukan tautan person) agar tidak bergantung pada urutan listener.
 */
final class LegacyListeners
{
    public function __construct(
        private readonly SharingPolicies $sharing,
        private readonly EmergencyAccessService $emergency,
        private readonly EncryptedFileStorage $storage,
    ) {}

    public function onUserAnonymized(UserAnonymized $event): void
    {
        $this->emergency->closeOpenRequestsForUser($event->userId);

        LegacyContact::query()->where(fn ($q) => $q->where('contact_user_id', $event->userId)->orWhere('owner_user_id', $event->userId))
            ->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);

        Document::query()->where('created_by_user_id', $event->userId)->each(function (Document $d) {
            foreach (DocumentVersion::query()->where('document_id', $d->id)->pluck('storage_path') as $path) {
                $this->storage->delete((string) $path);
            }
            $this->sharing->revokeAllFor('document', $d->id);
            $d->forceFill(['title' => 'Dokumen (akun dihapus)'])->save();   // judul dapat memuat data pribadi; baris dipertahankan sebagai catatan
            $d->delete();
        });

        Will::query()->where('created_by_user_id', $event->userId)->each(function (Will $w) {
            $this->sharing->revokeAllFor('will', $w->id);
            $w->forceFill(['status' => 'revoked', 'title' => 'Wasiat (akun dihapus)'])->save();
            $w->delete();
        });
    }
}
