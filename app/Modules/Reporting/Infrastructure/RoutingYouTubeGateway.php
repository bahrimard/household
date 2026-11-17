<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Reporting\Contracts\YouTubeGateway;
use App\Modules\Reporting\Data\UploadResult;
use App\Modules\Reporting\Infrastructure\Fake\FakeYouTubeGateway;
use App\Modules\Reporting\Infrastructure\Google\GatewaySelector;
use App\Modules\Reporting\Infrastructure\Google\GoogleCredentials;
use App\Modules\Reporting\Infrastructure\Google\HttpYouTubeGateway;

/** Lihat RoutingCalendarGateway: nyata bila terhubung dengan scope youtube.upload, selain itu palsu. */
final class RoutingYouTubeGateway implements YouTubeGateway
{
    public function __construct(
        private readonly GatewaySelector $selector,
        private readonly HttpYouTubeGateway $real,
        private readonly FakeYouTubeGateway $fake,
    ) {}

    public function isConnected(string $userId): bool
    {
        return $this->selector->useReal($userId, GoogleCredentials::SCOPE_YOUTUBE_UPLOAD) && $this->real->isConnected($userId);
    }

    public function upload(string $userId, string $localPath, string $title, string $description, string $privacy = 'private'): UploadResult
    {
        return $this->pick($userId)->upload($userId, $localPath, $title, $description, $privacy);
    }

    public function status(string $userId, string $externalId): string
    {
        return $this->pick($userId)->status($userId, $externalId);
    }

    private function pick(string $userId): YouTubeGateway
    {
        return $this->selector->useReal($userId, GoogleCredentials::SCOPE_YOUTUBE_UPLOAD) ? $this->real : $this->fake;
    }
}
