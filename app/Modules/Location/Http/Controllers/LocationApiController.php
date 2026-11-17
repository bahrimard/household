<?php

declare(strict_types=1);

namespace App\Modules\Location\Http\Controllers;

use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Location\Application\EmergencyService;
use App\Modules\Location\Application\FamilyLocations;
use App\Modules\Location\Application\LocationAccess;
use App\Modules\Location\Application\LocationIngest;
use App\Modules\Location\Application\SharingService;
use App\Modules\Location\Domain\ShareDuration;
use App\Modules\Location\Domain\SharePrecision;
use App\Modules\Location\Http\Requests\IngestRequest;
use App\Modules\Location\Http\Requests\SosRequest;
use App\Modules\Location\Http\Requests\StartShareRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * REST API klien seluler/PWA. Konteks rumah tangga lewat header `X-Household-Id`; autentikasi token Sanctum.
 * Klien harus jujur kepada pengguna: lokasi hanya terkirim saat sesi berbagi aktif dan aplikasi diizinkan membaca GPS.
 */
final class LocationApiController
{
    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly LocationAccess $access,
    ) {}

    /** POST /api/v1/location: batch titik lokasi (idempoten per waktu rekam). */
    public function store(IngestRequest $request, LocationIngest $ingest): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $this->access->assertCanShare($userId, $householdId);

        $result = $ingest->ingest($userId, $householdId, $request->validated('records'), $this->deviceId($request));

        return response()->json($result, 202);
    }

    /** GET /api/v1/location/family: lokasi terakhir hanya dari anggota yang memberi izin aktif. */
    public function family(Request $request, FamilyLocations $family): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $locations = $family->forViewer($userId, $this->current->requireId());

        return response()->json(['data' => array_map(fn ($s) => $s->toArray(), $locations)]);
    }

    /** POST /api/v1/location/sos: SOS/check-in; memberi tahu penerima cakupan emergency (idempoten via Idempotency-Key). */
    public function sos(SosRequest $request, EmergencyService $emergency): JsonResponse
    {
        $result = $emergency->raise(
            (string) $request->user()->getAuthIdentifier(), $this->current->requireId(),
            (string) ($request->validated('kind') ?? 'sos'),
            $request->validated('latitude'), $request->validated('longitude'), $request->validated('message'), $request->idempotencyKey(),
        );
        $incident = $result['incident'];

        return response()->json([
            'incident' => ['id' => $incident->id, 'kind' => $incident->kind, 'status' => $incident->status, 'notified' => $incident->notified_count],
            'contacts' => $result['recipients'],
            'duplicate' => $result['duplicate'],
        ], $result['duplicate'] ? 200 : 201);
    }

    /** POST /api/v1/location/share: mulai sesi berbagi. */
    public function startShare(StartShareRequest $request, SharingService $sharing): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $this->access->assertCanShare($userId, $householdId);

        $share = $sharing->start(
            $userId, $householdId,
            SharePrecision::parse($request->validated('precision')),
            ShareDuration::parse($request->validated('duration')),
            $request->boolean('save_history'),
            $this->deviceId($request),
        );

        return response()->json(['id' => $share->id, 'expires_at' => $share->expires_at?->toIso8601String(), 'precision' => $share->precision_mode], 201);
    }

    /** DELETE /api/v1/location/share: hentikan sesi berbagi. */
    public function stopShare(Request $request, SharingService $sharing): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $this->access->assertCanShare($userId, $householdId);

        return response()->json(['stopped' => $sharing->stop($userId, $householdId)]);
    }

    /** Id perangkat dari nama token (`device:<uuid>`), diisi server, bukan klien. */
    private function deviceId(Request $request): ?string
    {
        try {
            $name = (string) data_get($request->user()?->currentAccessToken(), 'name');
        } catch (Throwable) {
            return null;
        }

        return preg_match('/^device:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i', $name, $m) === 1 ? strtolower($m[1]) : null;
    }
}
