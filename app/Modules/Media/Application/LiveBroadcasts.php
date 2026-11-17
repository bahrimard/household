<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\MediaExternalLink;
use App\Modules\Reporting\Contracts\LiveStreamGateway;
use App\Modules\Reporting\Data\LiveBroadcast;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Siaran langsung aktivitas lewat LiveStreamGateway: membuat siaran, menyimpan watch URL, mengakhiri siaran. Kunci stream tidak disimpan. */
final class LiveBroadcasts
{
    public function __construct(
        private readonly ActivityService $activities,
        private readonly Auditor $auditor,
    ) {}

    public function available(): bool
    {
        return app()->bound(LiveStreamGateway::class);
    }

    /** @return array{0: MediaExternalLink, 1: LiveBroadcast} */
    public function start(string $userId, ActivityRecord $activity, string $title, string $privacy): array
    {
        if (! $this->activities->canManage($userId, $activity->household_id) || $this->activities->find($userId, $activity->household_id, $activity->id) === null) {
            throw new AuthorizationException('Anda tidak dapat menyiarkan aktivitas ini.');
        }
        if (! $this->available()) {
            throw new DomainRuleViolation('Integrasi siaran langsung belum aktif.', 'live');
        }
        if (! in_array($privacy, YouTubeUploads::PRIVACIES, true)) {
            throw new DomainRuleViolation('Privasi siaran tidak valid.', 'privacy');
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 100) {
            throw new DomainRuleViolation('Judul siaran wajib diisi (maks. 100 karakter).', 'title');
        }

        try {
            $broadcast = app(LiveStreamGateway::class)->createBroadcast($userId, $title, $privacy);
        } catch (RuntimeException $e) {
            Log::warning('Pembuatan siaran langsung gagal', ['error' => $e::class]);
            throw new DomainRuleViolation('Gagal membuat siaran langsung. Pastikan akun YouTube terhubung dan coba lagi.', 'live');
        }

        $link = MediaExternalLink::query()->create([
            'household_id' => $activity->household_id, 'activity_id' => $activity->id, 'provider' => 'youtube_live',
            'external_id' => $broadcast->externalId, 'url' => $broadcast->watchUrl, 'privacy' => $privacy, 'status' => 'live',
            'title' => $title, 'created_by_user_id' => $userId,
        ]);
        $this->auditor->record('media.live_started', $activity->household_id, 'activity', $activity->id, ['link_id' => $link->id, 'privacy' => $privacy], $userId);

        return [$link, $broadcast];
    }

    public function end(string $userId, ActivityRecord $activity, MediaExternalLink $link): void
    {
        if (! $this->activities->canManage($userId, $activity->household_id) || $link->activity_id !== $activity->id || $link->provider !== 'youtube_live') {
            throw new AuthorizationException('Anda tidak dapat mengakhiri siaran ini.');
        }
        if (! $this->available()) {
            throw new DomainRuleViolation('Integrasi siaran langsung belum aktif.', 'live');
        }
        try {
            app(LiveStreamGateway::class)->endBroadcast($userId, $link->external_id);
        } catch (RuntimeException $e) {
            Log::warning('Mengakhiri siaran gagal', ['error' => $e::class]);
            throw new DomainRuleViolation('Gagal mengakhiri siaran. Coba lagi.', 'live');
        }
        $link->update(['status' => 'ended']);
        $this->auditor->record('media.live_ended', $activity->household_id, 'activity', $activity->id, ['link_id' => $link->id], $userId);
    }
}
