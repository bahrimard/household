<?php

declare(strict_types=1);

namespace App\Modules\Reference\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Reference\Contracts\ReferenceLookup;
use App\Modules\Reference\Data\CountryView;
use App\Modules\Reference\Data\CurrencyView;
use App\Modules\Reference\Data\DatasetView;
use App\Modules\Reference\Data\LanguageView;
use App\Modules\Reference\Data\ReferenceValueView;
use App\Modules\Reference\Data\TimezoneView;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Halaman katalog data acuan (web) dan daftar acuan non-wilayah (JSON). Semua read-only. */
final class ReferenceController extends Controller
{
    use AuthorizesResources;

    /** Daftar nilai yang boleh diminta lewat API (kunci di ref_values). */
    private const VALUE_SETS = [
        ReferenceLookup::SET_GENDER, ReferenceLookup::SET_RELIGION, ReferenceLookup::SET_MARITAL_STATUS,
        ReferenceLookup::SET_BLOOD_TYPE, ReferenceLookup::SET_EDUCATION_LEVEL,
    ];

    public function __construct(private readonly ReferenceLookup $lookup) {}

    public function index(): View
    {
        $this->authorizeFor('reference.view');

        return view('reference::index', ['datasets' => $this->lookup->datasets()]);
    }

    public function countries(): JsonResponse
    {
        $this->authorizeFor('reference.view');

        return $this->respond(array_map(fn (CountryView $c) => $c->toArray(), $this->lookup->countries()));
    }

    public function currencies(Request $request): JsonResponse
    {
        $this->authorizeFor('reference.view');
        $all = $request->boolean('all');

        return $this->respond(array_map(fn (CurrencyView $c) => $c->toArray(), $this->lookup->currencies(! $all)));
    }

    public function timezones(Request $request): JsonResponse
    {
        $this->authorizeFor('reference.view');
        $data = $request->validate(['country' => ['nullable', 'string', 'size:2', 'alpha']]);

        return $this->respond(array_map(fn (TimezoneView $z) => $z->toArray(), $this->lookup->timezones($data['country'] ?? null)));
    }

    public function languages(Request $request): JsonResponse
    {
        $this->authorizeFor('reference.view');

        return $this->respond(array_map(fn (LanguageView $l) => $l->toArray(), $this->lookup->languages($request->boolean('supported'))));
    }

    public function values(string $set): JsonResponse
    {
        $this->authorizeFor('reference.view');
        abort_unless(in_array($set, self::VALUE_SETS, true), 404);

        return $this->respond(array_map(fn (ReferenceValueView $v) => $v->toArray(), $this->lookup->values($set)));
    }

    public function datasets(): JsonResponse
    {
        $this->authorizeFor('reference.view');

        return $this->respond(array_map(fn (DatasetView $d) => $d->toArray(), $this->lookup->datasets()));
    }

    /** @param  array<mixed>  $data */
    private function respond(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, max-age=300');
    }
}
