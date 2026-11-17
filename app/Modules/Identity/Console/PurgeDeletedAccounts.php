<?php

declare(strict_types=1);

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Application\AccountLifecycle;
use Illuminate\Console\Command;

final class PurgeDeletedAccounts extends Command
{
    protected $signature = 'identity:purge-deleted-accounts';

    protected $description = 'Anonimkan akun yang masa tenggang penghapusannya sudah habis';

    public function handle(AccountLifecycle $lifecycle): int
    {
        $this->info('Akun dianonimkan: '.$lifecycle->purgeDue());

        return self::SUCCESS;
    }
}
