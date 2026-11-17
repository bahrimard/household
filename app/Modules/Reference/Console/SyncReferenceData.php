<?php

declare(strict_types=1);

namespace App\Modules\Reference\Console;

use App\Modules\Reference\Application\ReferenceDataLoader;
use Illuminate\Console\Command;

final class SyncReferenceData extends Command
{
    protected $signature = 'reference:sync';

    protected $description = 'Muat ulang daftar acuan kecil (negara, mata uang, zona waktu, bahasa, daftar nilai) dan katalog dataset dari berkas modul (idempotent)';

    public function handle(ReferenceDataLoader $loader): int
    {
        foreach ($loader->loadAll() as $dataset => $count) {
            $this->line(sprintf('%-18s %d', $dataset, $count));
        }
        $this->info('Data acuan disinkronkan.');

        return self::SUCCESS;
    }
}
