<?php

declare(strict_types=1);

namespace App\Modules\Media\Infrastructure;

use App\Modules\Media\Application\MediaUploader;
use App\Modules\Media\Contracts\MediaLibrary;
use App\Modules\Media\Data\MediaView;
use App\Modules\Media\Models\MediaAsset;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Http\UploadedFile;

/** Implementasi MediaLibrary untuk modul lain (mis. lampiran chat). Otorisasi akses file tetap lewat controller galeri + Authorizer. */
final class DbMediaLibrary implements MediaLibrary
{
    public function __construct(private readonly MediaUploader $uploader) {}

    public function store(
        string $householdId,
        string $ownerPersonId,
        string $userId,
        UploadedFile $file,
        DataClassification $classification = DataClassification::Shared,
        ?string $activityId = null,
    ): MediaView {
        $asset = $this->uploader->store($householdId, $ownerPersonId, $userId, $file, $classification, $activityId);

        if ($asset->status === 'quarantined') {
            throw new DomainRuleViolation('Berkas terdeteksi berbahaya dan dikarantina.', 'file');
        }

        return $this->view($asset);
    }

    public function find(string $householdId, string $mediaId): ?MediaView
    {
        $asset = MediaAsset::query()->where('household_id', $householdId)->whereKey($mediaId)->first();

        return $asset === null ? null : $this->view($asset);
    }

    private function view(MediaAsset $a): MediaView
    {
        return new MediaView($a->id, $a->household_id, $a->owner_person_id, $a->type, $a->original_name, $a->mime, $a->size, $a->status, $a->classification);
    }
}
