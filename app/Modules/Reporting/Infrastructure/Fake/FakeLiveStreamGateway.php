<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Fake;

use App\Modules\Reporting\Contracts\LiveStreamGateway;
use App\Modules\Reporting\Data\LiveBroadcast;
use App\Modules\Reporting\Infrastructure\Google\GoogleApiException;
use Illuminate\Support\Str;

/** Adapter PALSU siaran langsung: tidak ada siaran sungguhan; kunci stream acak tanpa arti. */
final class FakeLiveStreamGateway implements LiveStreamGateway
{
    /** @var array<string, string> externalId → status (live|ended) */
    private array $broadcasts = [];

    public function createBroadcast(string $userId, string $title, string $privacy = 'private'): LiveBroadcast
    {
        if (! in_array($privacy, ['private', 'unlisted', 'public'], true)) {
            throw new GoogleApiException('Privasi siaran tidak valid.');
        }

        $id = 'fake-live-'.Str::lower((string) Str::ulid());
        $this->broadcasts[$id] = 'live';

        return new LiveBroadcast($id, 'https://youtube.invalid/watch?v='.$id, 'rtmp://live.invalid/live2', 'fake-'.Str::random(16));
    }

    public function endBroadcast(string $userId, string $externalId): void
    {
        if (isset($this->broadcasts[$externalId])) {
            $this->broadcasts[$externalId] = 'ended';
        }
    }

    /** @return array<string, string> untuk tes */
    public function broadcasts(): array
    {
        return $this->broadcasts;
    }
}
