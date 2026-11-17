<?php

declare(strict_types=1);

namespace App\Modules\Media\Console;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Media\Application\MediaDisk;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Console\Command;
use Throwable;

/** Verifikasi integritas berkas (PRD §12.6): hitung ulang sha256 dan tandai media yang hilang/berubah sebagai `failed`. */
final class VerifyIntegrity extends Command
{
    protected $signature = 'media:verify-integrity {--limit=200 : jumlah media diperiksa per proses (yang paling lama belum diperiksa)}';

    protected $description = 'Verifikasi sha256 berkas media di penyimpanan.';

    public function handle(MediaDisk $disks, Auditor $auditor): int
    {
        $checked = 0;
        $bad = 0;

        MediaAsset::query()->where('status', 'ready')->orderBy('updated_at')->limit(max(1, (int) $this->option('limit')))->get()
            ->each(function (MediaAsset $asset) use ($disks, $auditor, &$checked, &$bad) {
                $checked++;
                $ok = false;
                try {
                    $stream = $disks->forAsset($asset)->readStream($asset->path);
                    if (is_resource($stream)) {
                        $ctx = hash_init('sha256');
                        hash_update_stream($ctx, $stream);
                        fclose($stream);
                        $ok = hash_equals($asset->sha256, hash_final($ctx));
                    }
                } catch (Throwable) {
                    $ok = false;
                }

                if (! $ok) {
                    $bad++;
                    $asset->update(['status' => 'failed']);
                    $auditor->record('media.integrity_failed', $asset->household_id, 'media_asset', $asset->id, [], null);
                } else {
                    $asset->touch();
                }
            });

        $this->info("Diperiksa: {$checked}, bermasalah: {$bad}");

        return $bad > 0 ? self::FAILURE : self::SUCCESS;
    }
}
