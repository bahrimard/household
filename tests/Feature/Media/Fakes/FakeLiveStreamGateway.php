<?php

declare(strict_types=1);

namespace Tests\Feature\Media\Fakes;

use App\Modules\Reporting\Contracts\LiveStreamGateway;
use App\Modules\Reporting\Data\LiveBroadcast;
use RuntimeException;

final class FakeLiveStreamGateway implements LiveStreamGateway
{
    public bool $fails = false;

    /** @var list<string> */
    public array $ended = [];

    public function createBroadcast(string $userId, string $title, string $privacy = 'private'): LiveBroadcast
    {
        if ($this->fails) {
            throw new RuntimeException('akun belum diaktifkan untuk siaran langsung rahasia-xyz');
        }

        return new LiveBroadcast('live-1', 'https://youtube.com/watch?v=live-1', 'rtmp://ingest.example/live', 'KUNCI-RAHASIA-STREAM');
    }

    public function endBroadcast(string $userId, string $externalId): void
    {
        $this->ended[] = $externalId;
    }
}
