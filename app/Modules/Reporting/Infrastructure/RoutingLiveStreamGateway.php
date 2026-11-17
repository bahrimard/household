<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Reporting\Contracts\LiveStreamGateway;
use App\Modules\Reporting\Data\LiveBroadcast;
use App\Modules\Reporting\Infrastructure\Fake\FakeLiveStreamGateway;
use App\Modules\Reporting\Infrastructure\Google\GatewaySelector;
use App\Modules\Reporting\Infrastructure\Google\GoogleCredentials;
use App\Modules\Reporting\Infrastructure\Google\HttpLiveStreamGateway;

/** Lihat RoutingCalendarGateway: nyata bila terhubung dengan scope youtube, selain itu palsu. */
final class RoutingLiveStreamGateway implements LiveStreamGateway
{
    public function __construct(
        private readonly GatewaySelector $selector,
        private readonly HttpLiveStreamGateway $real,
        private readonly FakeLiveStreamGateway $fake,
    ) {}

    public function createBroadcast(string $userId, string $title, string $privacy = 'private'): LiveBroadcast
    {
        return $this->pick($userId)->createBroadcast($userId, $title, $privacy);
    }

    public function endBroadcast(string $userId, string $externalId): void
    {
        $this->pick($userId)->endBroadcast($userId, $externalId);
    }

    private function pick(string $userId): LiveStreamGateway
    {
        return $this->selector->useReal($userId, GoogleCredentials::SCOPE_YOUTUBE) ? $this->real : $this->fake;
    }
}
