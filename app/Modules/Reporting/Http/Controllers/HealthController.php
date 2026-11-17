<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Reporting\Application\HealthService;
use Illuminate\Http\JsonResponse;

/** GET /health: status database, Redis, dan antrean. JSON ringkas tanpa detail sensitif; 503 bila ada yang gagal. */
final class HealthController
{
    public function __invoke(HealthService $health): JsonResponse
    {
        $result = $health->run();

        return response()->json($result + ['time' => now()->toIso8601String()], $result['status'] === 'ok' ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
