<?php

declare(strict_types=1);

namespace App\Modules\Assets\Console;

use App\Modules\Assets\Application\DepreciationRunner;
use Illuminate\Console\Command;

final class RunDepreciation extends Command
{
    protected $signature = 'assets:run-depreciation {--date= : Posting penyusutan yang jatuh tempo sampai tanggal ini (Y-m-d), bawaan hari ini} {--household= : Batasi pada satu rumah tangga (UUID)}';

    protected $description = 'Posting penyusutan aset yang jatuh tempo (idempoten; periode terkunci dilewati dan dilaporkan)';

    public function handle(DepreciationRunner $runner): int
    {
        $date = $this->option('date');
        $household = $this->option('household');
        $asOf = is_string($date) && $date !== '' ? $date : now()->format('Y-m-d');
        if (\DateTimeImmutable::createFromFormat('!Y-m-d', $asOf) === false) {
            $this->error('Format tanggal harus Y-m-d.');

            return self::INVALID;
        }

        $report = $runner->run(is_string($household) && $household !== '' ? $household : null, $asOf);
        $this->info("Aset diproses: {$report['assets']}, diposting: {$report['posted']}, dilewati: {$report['skipped']}");
        foreach ($report['details'] as $d) {
            $this->warn("Dilewati {$d['asset']} periode {$d['period_no']} ({$d['period_end']}): {$d['reason']}");
        }

        return self::SUCCESS;
    }
}
