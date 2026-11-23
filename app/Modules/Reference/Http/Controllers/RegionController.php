<?php

declare(strict_types=1);

namespace App\Modules\Reference\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Reference\Contracts\PostalCodeDirectory;
use App\Modules\Reference\Contracts\RegionDirectory;
use App\Modules\Reference\Data\PostalCodeMatch;
use App\Modules\Reference\Data\RegionView;
use App\Modules\Reference\Domain\RegionCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;

/**
 * JSON wilayah untuk dropdown bertingkat dan pencarian. Dipakai web (sesi) dan API (token Sanctum).
 * Data publik tetapi tetap deny-by-default: akun harus aktif dan memegang izin reference.view.
 */
final class RegionController extends Controller
{
    use AuthorizesResources;

    public function __construct(private readonly RegionDirectory $regions, private readonly PostalCodeDirectory $postalCodes) {}

    /**
     * Tanpa parameter: daftar provinsi. `parent`: anak langsung. `q`: pencarian nama (opsional dengan `level`, `under`).
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeFor('reference.view');

        $data = $request->validate([
            'parent' => ['nullable', 'string', 'regex:'.RegionCode::PATTERN],
            'q' => ['nullable', 'string', 'min:2', 'max:60'],
            'level' => ['nullable', 'integer', 'between:1,4'],
            'under' => ['nullable', 'string', 'regex:'.RegionCode::PATTERN],
            'limit' => ['nullable', 'integer', 'between:1,50'],
        ]);

        if (isset($data['q'])) {
            $items = $this->regions->search(
                $data['q'],
                isset($data['level']) ? (int) $data['level'] : null,
                $data['under'] ?? null,
                (int) ($data['limit'] ?? 20),
            );

            return $this->respond(array_map(fn (RegionView $r) => $this->withLabel($r), $items));
        }

        $items = isset($data['parent']) ? $this->regions->children($data['parent']) : $this->regions->provinces();

        return $this->respond(array_map(fn (RegionView $r) => $r->toArray(), $items));
    }

    public function show(string $code): JsonResponse
    {
        $this->authorizeFor('reference.view');

        $path = RegionCode::isValid($code) ? $this->regions->path($code) : null;
        abort_if($path === null, 404);

        return $this->respond([
            'code' => $code,
            'label' => $path->label(),
            'path' => array_map(fn (RegionView $n) => $n->toArray(), $path->nodes),
        ]);
    }

    /**
     * Kode pos untuk satu kelurahan/desa: `data` = daftar string 5 digit (kosong bila belum ada datanya).
     * 404 bila kode bukan kelurahan/desa yang dikenal.
     */
    public function postalCodes(string $code): JsonResponse
    {
        $this->authorizeFor('reference.view');

        $region = RegionCode::isValid($code) ? $this->regions->find($code) : null;
        abort_if($region === null || $region->level !== 4, 404);

        return $this->respond($this->postalCodes->forVillage($code));
    }

    /**
     * Pencarian terbalik: kode pos 5 digit → kelurahan/desa yang memakainya, masing-masing dengan rantai kode dan nama
     * (provinsi sampai kelurahan/desa). Satu kode pos bisa mencakup banyak kelurahan/desa. `data` kosong bila tak dikenal;
     * `meta.truncated` true bila hasil melebihi `limit` (bawaan 100, maks 200). Masukan salah menghasilkan 422.
     */
    public function villagesByPostalCode(Request $request, string $postal): JsonResponse
    {
        $this->authorizeFor('reference.view');

        $data = Validator::make(
            ['postal' => $postal, 'limit' => $request->query('limit')],
            ['postal' => ['required', 'regex:/^[0-9]{5}$/'], 'limit' => ['nullable', 'integer', 'between:1,200']],
            ['postal.regex' => 'Kode pos harus 5 digit angka.'],
        )->validate();
        $limit = (int) ($data['limit'] ?? 100);

        $matches = $this->postalCodes->villagesFor($postal, $limit);
        $total = count($matches) < $limit ? count($matches) : $this->postalCodes->countVillagesFor($postal);

        return response()->json([
            'data' => array_map(fn (PostalCodeMatch $m) => $m->toArray(), $matches),
            'meta' => ['postal_code' => $postal, 'total' => $total, 'limit' => $limit, 'truncated' => $total > count($matches)],
        ])->header('Cache-Control', 'private, max-age=300');
    }

    /** @return array<string, mixed> */
    private function withLabel(RegionView $r): array
    {
        $path = $this->regions->path($r->code);

        return $r->toArray() + [
            'label' => $path?->label() ?? $r->name,
            'path_codes' => $path === null ? [$r->code] : array_map(fn (RegionView $n) => $n->code, $path->nodes),
        ];
    }

    /** @param  array<mixed>  $data */
    private function respond(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, max-age=300');
    }
}
