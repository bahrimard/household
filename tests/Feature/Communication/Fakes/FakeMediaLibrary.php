<?php

declare(strict_types=1);

namespace Tests\Feature\Communication\Fakes;

use App\Modules\Media\Contracts\MediaLibrary;
use App\Modules\Media\Data\MediaView;
use App\Shared\Domain\DataClassification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/** MediaLibrary palsu: tidak menyimpan berkas, hanya mengembalikan metadata. */
final class FakeMediaLibrary implements MediaLibrary
{
    /** @var array<string, MediaView> */
    public array $stored = [];

    public function store(
        string $householdId,
        string $ownerPersonId,
        string $userId,
        UploadedFile $file,
        DataClassification $classification = DataClassification::Shared,
        ?string $activityId = null,
    ): MediaView {
        $view = new MediaView((string) Str::uuid(), $householdId, $ownerPersonId, 'document', $file->getClientOriginalName(), (string) $file->getMimeType(), (int) $file->getSize(), 'ready', $classification->value);
        $this->stored[$view->id] = $view;

        return $view;
    }

    public function find(string $householdId, string $mediaId): ?MediaView
    {
        return $this->stored[$mediaId] ?? null;
    }
}
