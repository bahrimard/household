<?php

declare(strict_types=1);

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Media\Application\MediaAccess;
use App\Modules\Media\Application\MediaStreamer;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Satu-satunya jalur akses isi berkas (tidak ada URL publik). Setiap permintaan: resource dibatasi rumah tangga aktif,
 * Authorizer/MediaAccess diperiksa di server, dan hasilnya (diizinkan maupun ditolak) dicatat di file_access_logs.
 */
final class MediaFileController
{
    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly MediaAccess $access,
        private readonly MediaStreamer $streamer,
        private readonly Auditor $auditor,
    ) {}

    public function view(Request $request, string $asset): Response
    {
        return $this->serve($request, $asset, 'view', false);
    }

    public function download(Request $request, string $asset): Response
    {
        return $this->serve($request, $asset, 'download', true);
    }

    public function thumb(Request $request, string $asset): Response
    {
        $model = $this->authorizedAsset($request, $asset, 'thumb');
        abort_if($model->thumb_path === null, 404);
        $this->auditor->fileAccess('media_asset', $model->id, 'thumb', $model->household_id, (string) $request->user()->id);

        return $this->streamer->thumbnail($model);
    }

    private function serve(Request $request, string $asset, string $action, bool $download): Response
    {
        $model = $this->authorizedAsset($request, $asset, $action);
        $userId = (string) $request->user()->id;

        $this->auditor->fileAccess('media_asset', $model->id, $action, $model->household_id, $userId);

        // Pemirsa selain pemilik tidak menerima EXIF/GPS bawaan berkas JPEG.
        return $this->streamer->respond($request, $model, $download, ! $this->access->isOwner($userId, $model));
    }

    private function authorizedAsset(Request $request, string $assetId, string $action): MediaAsset
    {
        $householdId = $this->current->requireId();
        $userId = (string) $request->user()->id;

        $asset = MediaAsset::query()->whereKey($assetId)->first();
        abort_if($asset === null, 404);

        if ($asset->household_id !== $householdId) {
            // Lintas rumah tangga: jangan bocorkan keberadaan, tetapi catat percobaannya.
            $this->auditor->fileAccess('media_asset', $asset->id, 'denied_'.$action, $householdId, $userId);
            abort(404);
        }

        if (! $this->access->canDownload($userId, $asset)) {
            $this->auditor->fileAccess('media_asset', $asset->id, 'denied_'.$action, $householdId, $userId);
            abort(403, 'Anda tidak memiliki akses ke berkas ini.');
        }

        return $asset;
    }
}
