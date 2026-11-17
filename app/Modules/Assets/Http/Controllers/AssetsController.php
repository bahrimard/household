<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Assets\Application\AssetAccess;
use App\Modules\Assets\Application\AssetService;
use App\Modules\Assets\Models\Asset;
use App\Modules\Family\Contracts\CurrentHousehold;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Dasar controller aset: rumah tangga aktif + otorisasi sisi server pada setiap aksi (web dan API).
 * Aset selalu dicari di rumah tangga aktif lebih dulu (anti-IDOR); aset yang tidak boleh dilihat pengguna (privat milik
 * orang lain) dijawab 404 agar keberadaannya tidak bocor.
 */
abstract class AssetsController
{
    use AuthorizesResources;

    public function __construct(
        protected readonly CurrentHousehold $current,
        protected readonly AssetService $assets,
        protected readonly AssetAccess $access,
    ) {}

    /** Rumah tangga aktif setelah memastikan peran pengguna memiliki izin. Selalu dipanggil di awal setiap aksi. */
    protected function household(string $permission): string
    {
        $id = $this->current->requireId();
        $this->authorizeFor($permission, ResourceContext::household($id));
        view()->share('currency', $this->current->view()->baseCurrency ?? 'IDR');
        view()->share('householdToday', CarbonImmutable::now($this->current->view()->timezone ?? 'UTC')->format('Y-m-d'));

        return $id;
    }

    protected function userId(): string
    {
        return (string) auth()->id();
    }

    /**
     * Aset pada rumah tangga aktif, setelah otorisasi izin peran + kepemilikan/klasifikasi aset.
     * 404 bila tidak ada di rumah tangga ini atau tidak boleh dilihat; 403 bila terlihat tetapi tidak berhak melakukan aksi.
     */
    protected function asset(string $permission, string $assetId): Asset
    {
        $householdId = $this->household($permission);
        $asset = $this->assets->find($householdId, $assetId) ?? abort(404);
        if (! $this->access->canView($asset, $this->userId())) {
            abort(404);
        }
        $this->access->authorize($permission, $asset, $this->userId());

        return $asset;
    }

    /**
     * Daftar pemilik dari request: `owners` (API: [{person_id, percent}]) atau `owner_percent` (form: person_id => persen,
     * kosong = bukan pemilik).
     *
     * @return list<array{person_id: string, percent: mixed}>
     */
    protected function ownersFrom(Request $request): array
    {
        $owners = $request->input('owners');
        if (is_array($owners)) {
            return array_values(array_map(fn ($o) => ['person_id' => (string) ($o['person_id'] ?? ''), 'percent' => $o['percent'] ?? ''], array_filter($owners, 'is_array')));
        }
        $map = $request->input('owner_percent');
        $result = [];
        if (is_array($map)) {
            foreach ($map as $personId => $percent) {
                if (is_string($percent) && trim($percent) !== '') {
                    $result[] = ['person_id' => (string) $personId, 'percent' => trim($percent)];
                }
            }
        }

        return $result;
    }
}
