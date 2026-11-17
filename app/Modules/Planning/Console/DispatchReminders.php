<?php

declare(strict_types=1);

namespace App\Modules\Planning\Console;

use App\Modules\Planning\Application\ReminderDispatcher;
use Illuminate\Console\Command;

final class DispatchReminders extends Command
{
    protected $signature = 'planning:dispatch-reminders';

    protected $description = 'Kirim pengingat yang jatuh tempo (idempoten; aman dijalankan tiap menit).';

    public function handle(ReminderDispatcher $dispatcher): int
    {
        $sent = $dispatcher->dispatchDue();
        $this->info("Pengingat terkirim: {$sent}");

        return self::SUCCESS;
    }
}
