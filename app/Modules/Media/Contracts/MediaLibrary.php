<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts;

use App\Modules\Media\Data\MediaView;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Http\UploadedFile;

/** Penyimpanan media tervalidasi untuk modul lain (mis. lampiran chat). Otorisasi akses file tetap lewat Authorizer. */
interface MediaLibrary
{
    /** @throws DomainRuleViolation bila tipe/ukuran tidak valid atau terdeteksi malware */
    public function store(
        string $householdId,
        string $ownerPersonId,
        string $userId,
        UploadedFile $file,
        DataClassification $classification = DataClassification::Shared,
        ?string $activityId = null,
    ): MediaView;

    public function find(string $householdId, string $mediaId): ?MediaView;
}
