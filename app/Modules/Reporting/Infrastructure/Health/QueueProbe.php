<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Health;

use App\Modules\Reporting\Application\HealthProbe;
use Illuminate\Support\Facades\Queue;

/** Memastikan koneksi antrean default dapat dihubungi (membaca ukuran antrean). Driver `sync` selalu sehat. */
final class QueueProbe implements HealthProbe
{
    public function name(): string
    {
        return 'queue';
    }

    public function check(): string
    {
        if (config('queue.connections.'.config('queue.default').'.driver') === 'sync') {
            return 'ok';
        }

        Queue::connection()->size();

        return 'ok';
    }
}
