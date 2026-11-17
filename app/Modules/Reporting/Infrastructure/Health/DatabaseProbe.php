<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Health;

use App\Modules\Reporting\Application\HealthProbe;
use Illuminate\Support\Facades\DB;

final class DatabaseProbe implements HealthProbe
{
    public function name(): string
    {
        return 'database';
    }

    public function check(): string
    {
        DB::select('select 1');

        return 'ok';
    }
}
