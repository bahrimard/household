<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Health;

use App\Modules\Reporting\Application\HealthProbe;
use Illuminate\Support\Facades\Redis;

/** Memeriksa Redis hanya bila dipakai sebagai cache, sesi, atau antrean; selain itu dilewati. */
final class RedisProbe implements HealthProbe
{
    public function name(): string
    {
        return 'redis';
    }

    public function check(): string
    {
        if (! $this->inUse()) {
            return 'skipped';
        }

        Redis::connection()->ping();

        return 'ok';
    }

    private function inUse(): bool
    {
        $cacheDriver = config('cache.stores.'.config('cache.default').'.driver');
        $queueDriver = config('queue.connections.'.config('queue.default').'.driver');

        return $cacheDriver === 'redis' || $queueDriver === 'redis' || config('session.driver') === 'redis';
    }
}
