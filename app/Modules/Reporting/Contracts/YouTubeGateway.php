<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Contracts;

use App\Modules\Reporting\Data\UploadResult;

/** Port unggah YouTube (YouTube Data API v3 resmi). Unggahan bisa lambat/gagal: pemanggil memakai job + retry. */
interface YouTubeGateway
{
    public function isConnected(string $userId): bool;

    /** @param  'private'|'unlisted'|'public'  $privacy */
    public function upload(string $userId, string $localPath, string $title, string $description, string $privacy = 'private'): UploadResult;

    public function status(string $userId, string $externalId): string;
}
