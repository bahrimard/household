<?php

declare(strict_types=1);

namespace App\Modules\Media\Jobs;

use App\Modules\Media\Application\YouTubeUploads;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Menjalankan satu percobaan unggah YouTube. Keputusan retry/backoff dan pencatatan ada di YouTubeUploads (tabel upload_jobs);
 * di sini percobaan ulang dijadwalkan lewat release() sesuai jeda yang dihitung.
 */
final class ProcessYouTubeUpload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Batas teknis antrean; batas logis ada di upload_jobs.max_attempts. */
    public int $tries = 20;

    public int $timeout = 3600;

    public function __construct(public readonly string $uploadJobId) {}

    public function handle(YouTubeUploads $uploads): void
    {
        $delay = $uploads->attempt($this->uploadJobId);
        if ($delay !== null) {
            $this->release($delay);
        }
    }
}
