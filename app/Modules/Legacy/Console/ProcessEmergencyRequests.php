<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Console;

use App\Modules\Legacy\Application\EmergencyAccessService;
use Illuminate\Console\Command;

final class ProcessEmergencyRequests extends Command
{
    protected $signature = 'legacy:process-emergency-requests';

    protected $description = 'Setujui otomatis permintaan akses darurat yang masa tunggunya habis dan akhiri akses yang kedaluwarsa';

    public function handle(EmergencyAccessService $service): int
    {
        $result = $service->processDue();
        $this->info(sprintf('Disetujui otomatis: %d, akses berakhir: %d, permintaan manual kedaluwarsa: %d', $result['approved'], $result['expired'], $result['stale']));

        return self::SUCCESS;
    }
}
