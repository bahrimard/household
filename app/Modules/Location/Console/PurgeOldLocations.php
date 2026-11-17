<?php

declare(strict_types=1);

namespace App\Modules\Location\Console;

use App\Modules\Location\Application\RetentionService;
use Illuminate\Console\Command;

final class PurgeOldLocations extends Command
{
    protected $signature = 'location:purge-old';

    protected $description = 'Hapus rekaman lokasi yang melewati masa simpan, hapus koordinat insiden lama, dan tutup sesi berbagi yang kedaluwarsa';

    public function handle(RetentionService $retention): int
    {
        $result = $retention->purge();
        $this->info("Rekaman dihapus: {$result['records']}; insiden dibersihkan: {$result['incidents_scrubbed']}; sesi kedaluwarsa: {$result['shares_expired']}");

        return self::SUCCESS;
    }
}
