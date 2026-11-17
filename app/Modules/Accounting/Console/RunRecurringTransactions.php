<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Console;

use App\Modules\Accounting\Application\RecurringService;
use Illuminate\Console\Command;

final class RunRecurringTransactions extends Command
{
    protected $signature = 'accounting:run-recurring {--date= : Jalankan seolah-olah hari ini adalah tanggal ini (Y-m-d)}';

    protected $description = 'Buat transaksi dari transaksi berulang yang jatuh tempo (idempoten)';

    public function handle(RecurringService $recurring): int
    {
        $date = $this->option('date');
        $stats = $recurring->runDue(is_string($date) && $date !== '' ? $date : null);
        $this->info("Dibuat: {$stats['created']}, diposting: {$stats['posted']}, gagal: {$stats['failed']}");

        return self::SUCCESS;
    }
}
