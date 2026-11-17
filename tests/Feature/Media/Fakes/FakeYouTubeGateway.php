<?php

declare(strict_types=1);

namespace Tests\Feature\Media\Fakes;

use App\Modules\Reporting\Contracts\YouTubeGateway;
use App\Modules\Reporting\Data\UploadResult;
use RuntimeException;

final class FakeYouTubeGateway implements YouTubeGateway
{
    public bool $connected = true;

    /** @var int berapa kali upload pertama gagal */
    public int $failTimes = 0;

    public string $failMessage = 'quotaExceeded: kuota harian habis';

    /** @var list<array{user: string, path: string, size: int, title: string, description: string, privacy: string, existed: bool}> */
    public array $uploads = [];

    public int $calls = 0;

    public function isConnected(string $userId): bool
    {
        return $this->connected;
    }

    public function upload(string $userId, string $localPath, string $title, string $description, string $privacy = 'private'): UploadResult
    {
        $this->calls++;
        if ($this->calls <= $this->failTimes) {
            throw new RuntimeException($this->failMessage);
        }
        $this->uploads[] = ['user' => $userId, 'path' => $localPath, 'size' => (int) filesize($localPath), 'title' => $title, 'description' => $description, 'privacy' => $privacy, 'existed' => is_file($localPath)];

        return new UploadResult('yt-'.$this->calls, 'https://youtu.be/yt-'.$this->calls, 'processing');
    }

    public function status(string $userId, string $externalId): string
    {
        return 'ready';
    }
}
