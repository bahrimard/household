<?php

declare(strict_types=1);

namespace App\Modules\Family\Http\Middleware;

use App\Modules\Family\Contracts\CurrentHousehold;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Memastikan ada rumah tangga aktif yang valid untuk request ini. */
final class EnsureHousehold
{
    public function __construct(private readonly CurrentHousehold $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->current->id() === null) {
            // Header X-Household-Id yang eksplisit tapi bukan keanggotaan pemanggil → 403 (bukan fallback diam-diam).
            if ($request->hasHeader('X-Household-Id')) {
                abort(403, 'Anda bukan anggota rumah tangga tersebut.');
            }
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'Pilih rumah tangga terlebih dahulu (header X-Household-Id).'], 409);
            }

            return redirect()->route('households.create')->with('status', 'Buat rumah tangga terlebih dahulu untuk mulai.');
        }

        return $next($request);
    }
}
