<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Fake;

use App\Modules\Reporting\Contracts\YouTubeGateway;
use App\Modules\Reporting\Data\UploadResult;
use App\Modules\Reporting\Infrastructure\Google\GoogleApiException;
use Illuminate\Support\Str;

/** Adapter PALSU YouTube: tidak mengunggah apa pun; menyimpan metadata di memori. URL menunjuk domain tidak valid. */
final class FakeYouTubeGateway implements YouTubeGateway
{
    /** @var array<string, array{user: string, title: string, privacy: string, status: string}> */
    private array $uploads = [];

    public function isConnected(string $userId): bool
    {
        return true;
    }

    public function upload(string $userId, string $localPath, string $title, string $description, string $privacy = 'private'): UploadResult
    {
        if (! in_array($privacy, ['private', 'unlisted', 'public'], true)) {
            throw new GoogleApiException('Privasi video tidak valid.');
        }

        $id = 'fake-yt-'.Str::lower((string) Str::ulid());
        $this->uploads[$id] = ['user' => $userId, 'title' => $title, 'privacy' => $privacy, 'status' => 'ready'];

        return new UploadResult($id, 'https://youtube.invalid/watch?v='.$id, 'ready');
    }

    public function status(string $userId, string $externalId): string
    {
        $upload = $this->uploads[$externalId] ?? null;

        return $upload !== null && $upload['user'] === $userId ? $upload['status'] : 'failed';
    }

    /** @return array<string, array{user: string, title: string, privacy: string, status: string}> untuk tes */
    public function uploads(): array
    {
        return $this->uploads;
    }
}
