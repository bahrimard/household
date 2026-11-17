<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Media\Jobs\ProcessYouTubeUpload;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaExternalLink;
use App\Modules\Media\Models\UploadJob;
use App\Modules\Planning\Contracts\Notifier;
use App\Modules\Reporting\Contracts\YouTubeGateway;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Unggah ke YouTube lewat YouTubeGateway (PRD §12.9) sebagai pekerjaan antrean dengan retry/backoff yang tercatat di
 * `upload_jobs` dan jejak audit. Wajib persetujuan eksplisit pengguna; berkas asli tetap tersimpan di arsip aplikasi.
 */
final class YouTubeUploads
{
    public const PRIVACIES = ['private', 'unlisted', 'public'];

    public function __construct(
        private readonly MediaAccess $access,
        private readonly MediaDisk $disks,
        private readonly Auditor $auditor,
    ) {}

    public function available(): bool
    {
        return app()->bound(YouTubeGateway::class);
    }

    public function connected(string $userId): bool
    {
        if (! $this->available()) {
            return false;
        }
        try {
            return app(YouTubeGateway::class)->isConnected($userId);
        } catch (Throwable) {
            return false;
        }
    }

    public function enqueue(string $userId, MediaAsset $asset, string $title, string $description, string $privacy, bool $consent): UploadJob
    {
        if (! $consent) {
            throw new DomainRuleViolation('Unggah ke YouTube memerlukan persetujuan eksplisit Anda.', 'consent');
        }
        if (! in_array($privacy, self::PRIVACIES, true)) {
            throw new DomainRuleViolation('Privasi YouTube tidak valid.', 'privacy');
        }
        if (! $this->access->canView($userId, $asset) || ! $this->access->canUpload($userId, $asset->household_id)) {
            throw new AuthorizationException('Anda tidak dapat mengunggah media ini ke YouTube.');
        }
        if ($asset->type !== 'video' || $asset->status !== 'ready') {
            throw new DomainRuleViolation('Hanya video berstatus siap yang dapat diunggah ke YouTube.', 'asset');
        }
        if (! $this->available()) {
            throw new DomainRuleViolation('Integrasi YouTube belum aktif.', 'youtube');
        }
        if (! $this->connected($userId)) {
            throw new DomainRuleViolation('Akun YouTube Anda belum terhubung.', 'youtube');
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 100) {
            throw new DomainRuleViolation('Judul wajib diisi (maks. 100 karakter).', 'title');
        }
        if (UploadJob::query()->where('media_asset_id', $asset->id)->where('target', 'youtube')->whereIn('status', ['queued', 'processing'])->exists()) {
            throw new DomainRuleViolation('Unggahan untuk video ini sedang berjalan.', 'asset');
        }

        $job = UploadJob::query()->create([
            'household_id' => $asset->household_id, 'media_asset_id' => $asset->id, 'user_id' => $userId, 'target' => 'youtube',
            'status' => 'queued', 'attempts' => 0, 'max_attempts' => (int) config('media.youtube.max_attempts', 3),
            'params' => ['title' => $title, 'description' => mb_substr($description, 0, 5000), 'privacy' => $privacy],
        ]);
        $this->auditor->record('media.upload_queued', $asset->household_id, 'upload_job', $job->id, ['media_asset_id' => $asset->id, 'target' => 'youtube', 'privacy' => $privacy], $userId);

        ProcessYouTubeUpload::dispatch($job->id);

        return $job;
    }

    /** Coba ulang pekerjaan yang gagal (oleh pengunggah atau pengelola media). */
    public function retry(string $userId, UploadJob $job): void
    {
        $asset = MediaAsset::query()->where('household_id', $job->household_id)->whereKey($job->media_asset_id)->firstOrFail();
        if ($job->user_id !== $userId && ! $this->access->canManage($userId, $asset)) {
            throw new AuthorizationException('Anda tidak dapat mengulang pekerjaan ini.');
        }
        if ($job->status !== 'failed') {
            throw new DomainRuleViolation('Hanya pekerjaan yang gagal yang dapat diulang.', 'job');
        }

        $job->update(['status' => 'queued', 'attempts' => 0, 'last_error' => null, 'finished_at' => null, 'next_attempt_at' => null]);
        $this->auditor->record('media.upload_retried', $job->household_id, 'upload_job', $job->id, [], $userId);

        ProcessYouTubeUpload::dispatch($job->id);
    }

    /**
     * Satu percobaan unggah. Idempoten: pekerjaan yang sudah selesai/gagal-final dilewati.
     *
     * @return int|null jeda detik sebelum percobaan berikutnya bila perlu diulang, null bila selesai (sukses atau gagal final)
     */
    public function attempt(string $jobId): ?int
    {
        $job = UploadJob::query()->find($jobId);
        if ($job === null || in_array($job->status, ['done', 'failed'], true)) {
            return null;
        }
        $asset = MediaAsset::query()->find($job->media_asset_id);
        if ($asset === null || $asset->status !== 'ready') {
            $this->fail($job, 'Media tidak tersedia.');

            return null;
        }

        $job->update(['status' => 'processing', 'attempts' => $job->attempts + 1, 'started_at' => now(), 'next_attempt_at' => null]);
        $params = (array) $job->params;
        $temp = null;

        try {
            $gateway = app(YouTubeGateway::class);
            $temp = $this->localCopy($asset);
            $result = $gateway->upload((string) $job->user_id, $temp, (string) ($params['title'] ?? $asset->original_name), (string) ($params['description'] ?? ''), (string) ($params['privacy'] ?? 'private'));

            $link = DB::transaction(function () use ($job, $asset, $result, $params) {
                $link = MediaExternalLink::query()->create([
                    'household_id' => $asset->household_id, 'media_asset_id' => $asset->id, 'activity_id' => $asset->activity_id,
                    'provider' => 'youtube', 'external_id' => $result->externalId, 'url' => $result->url,
                    'privacy' => (string) ($params['privacy'] ?? 'private'), 'status' => $result->status, 'title' => $params['title'] ?? null,
                    'created_by_user_id' => $job->user_id,
                ]);
                $job->update(['status' => 'done', 'external_link_id' => $link->id, 'last_error' => null, 'finished_at' => now()]);

                return $link;
            });

            $this->auditor->record('media.youtube_uploaded', $asset->household_id, 'upload_job', $job->id, ['media_asset_id' => $asset->id, 'link_id' => $link->id, 'attempts' => $job->attempts], $job->user_id);
            $this->notify($job, 'media.youtube_uploaded', 'Video terunggah ke YouTube', (string) ($params['title'] ?? $asset->original_name), $asset);

            return null;
        } catch (RuntimeException $e) {
            // Pesan penyedia dapat memuat detail internal: simpan versi dipendekkan, tanpa rahasia (token tidak pernah ada di sini).
            $message = Str::limit(preg_replace('/\s+/', ' ', $e->getMessage()) ?? 'gagal', 200, '…');
            if ($job->attempts >= $job->max_attempts) {
                $this->fail($job, $message);
                $this->notify($job, 'media.youtube_failed', 'Unggahan YouTube gagal', 'Percobaan habis. Anda dapat mengulang dari halaman media.', $asset);

                return null;
            }

            $backoff = (array) config('media.youtube.backoff', [60, 300, 900]);
            $delay = (int) ($backoff[min($job->attempts - 1, count($backoff) - 1)] ?? 60);
            $job->update(['status' => 'queued', 'last_error' => $message, 'next_attempt_at' => now()->addSeconds($delay)]);
            $this->auditor->record('media.youtube_upload_retry', $asset->household_id, 'upload_job', $job->id, ['attempt' => $job->attempts, 'delay' => $delay], $job->user_id);

            return $delay;
        } finally {
            if ($temp !== null) {
                @unlink($temp);
            }
        }
    }

    private function fail(UploadJob $job, string $message): void
    {
        $job->update(['status' => 'failed', 'last_error' => $message, 'finished_at' => now()]);
        $this->auditor->record('media.youtube_upload_failed', $job->household_id, 'upload_job', $job->id, ['attempts' => $job->attempts], $job->user_id);
    }

    private function notify(UploadJob $job, string $type, string $title, string $body, MediaAsset $asset): void
    {
        if ($job->user_id === null || ! app()->bound(Notifier::class)) {
            return;
        }
        try {
            app(Notifier::class)->notify($job->user_id, $type, $title, $body, ['media_asset_id' => $asset->id], $asset->household_id, '/gallery/'.$asset->id);
        } catch (Throwable) {
            // notifikasi tidak boleh menggagalkan pekerjaan
        }
    }

    /** Salinan sementara berkas (gateway butuh jalur lokal; disk bisa S3). */
    private function localCopy(MediaAsset $asset): string
    {
        $stream = $this->disks->forAsset($asset)->readStream($asset->path);
        $temp = tempnam(sys_get_temp_dir(), 'hhyt');
        if (! is_resource($stream) || $temp === false) {
            throw new RuntimeException('Berkas sumber tidak dapat dibaca.');
        }
        $out = fopen($temp, 'wb');
        if ($out === false) {
            fclose($stream);
            throw new RuntimeException('Berkas sementara tidak dapat dibuat.');
        }
        stream_copy_to_stream($stream, $out);
        fclose($stream);
        fclose($out);

        return $temp;
    }
}
