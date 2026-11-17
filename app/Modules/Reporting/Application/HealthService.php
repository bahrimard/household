<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use Illuminate\Support\Facades\Log;
use Throwable;

/** Menjalankan semua probe; hasil hanya berisi status singkat per komponen (PRD §17.3 health checks). */
final class HealthService
{
    /** @param  list<HealthProbe>  $probes */
    public function __construct(private readonly array $probes) {}

    /** @return array{status: 'ok'|'degraded', checks: array<string, string>} */
    public function run(): array
    {
        $checks = [];
        foreach ($this->probes as $probe) {
            try {
                $result = $probe->check();
            } catch (Throwable $e) {
                // Detail galat hanya ke log, tidak ke respons.
                Log::warning('Health probe gagal', ['probe' => $probe->name(), 'exception' => $e::class]);
                $result = 'fail';
            }
            $checks[$probe->name()] = in_array($result, ['ok', 'skipped'], true) ? $result : 'fail';
        }

        return ['status' => in_array('fail', $checks, true) ? 'degraded' : 'ok', 'checks' => $checks];
    }
}
