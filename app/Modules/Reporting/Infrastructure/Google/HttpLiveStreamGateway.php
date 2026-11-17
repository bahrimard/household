<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

use App\Modules\Reporting\Contracts\LiveStreamGateway;
use App\Modules\Reporting\Data\LiveBroadcast;

/**
 * Adapter nyata YouTube Live (liveBroadcasts + liveStreams + bind). Memerlukan kanal yang sudah diaktifkan
 * untuk siaran langsung. Belum diverifikasi terhadap Google sungguhan.
 */
final class HttpLiveStreamGateway implements LiveStreamGateway
{
    private const BASE = 'https://www.googleapis.com/youtube/v3';

    private const PRIVACY = ['private', 'unlisted', 'public'];

    public function __construct(private readonly GoogleApiClient $api) {}

    public function createBroadcast(string $userId, string $title, string $privacy = 'private'): LiveBroadcast
    {
        if (! in_array($privacy, self::PRIVACY, true)) {
            throw new GoogleApiException('Privasi siaran tidak valid.');
        }
        $title = mb_substr($title, 0, 100);

        $broadcast = $this->api->request($userId, 'POST', self::BASE.'/liveBroadcasts', [
            'query' => ['part' => 'snippet,status,contentDetails'],
            'json' => [
                'snippet' => ['title' => $title, 'scheduledStartTime' => now()->utc()->addMinute()->toIso8601String()],
                'status' => ['privacyStatus' => $privacy, 'selfDeclaredMadeForKids' => false],
                'contentDetails' => ['enableAutoStart' => false, 'enableAutoStop' => true],
            ],
        ]);
        $broadcastId = $broadcast->json('id');

        $stream = $this->api->request($userId, 'POST', self::BASE.'/liveStreams', [
            'query' => ['part' => 'snippet,cdn'],
            'json' => [
                'snippet' => ['title' => $title],
                'cdn' => ['frameRate' => 'variable', 'ingestionType' => 'rtmp', 'resolution' => 'variable'],
            ],
        ]);
        $streamId = $stream->json('id');
        $ingestUrl = $stream->json('cdn.ingestionInfo.ingestionAddress');
        $streamKey = $stream->json('cdn.ingestionInfo.streamName');

        if (! is_string($broadcastId) || ! is_string($streamId) || ! is_string($ingestUrl) || ! is_string($streamKey)) {
            throw new GoogleApiException('Respons YouTube Live tidak lengkap.', $stream->status());
        }

        $this->api->request($userId, 'POST', self::BASE.'/liveBroadcasts/bind', [
            'query' => ['id' => $broadcastId, 'part' => 'id,contentDetails', 'streamId' => $streamId],
        ]);

        return new LiveBroadcast($broadcastId, 'https://www.youtube.com/watch?v='.$broadcastId, $ingestUrl, $streamKey);
    }

    public function endBroadcast(string $userId, string $externalId): void
    {
        // 404 (siaran sudah tidak ada) dianggap selesai agar pemanggilan idempoten.
        $this->api->request($userId, 'POST', self::BASE.'/liveBroadcasts/transition', [
            'query' => ['broadcastStatus' => 'complete', 'id' => $externalId, 'part' => 'status'],
        ], allow: [404]);
    }
}
