<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Legacy\Application\LegacyAccess;
use App\Modules\Legacy\Application\WillService;
use App\Modules\Legacy\Infrastructure\SharingLedger;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\DocumentVersion;
use App\Modules\Legacy\Models\Will;
use App\Modules\Legacy\Models\WillVersion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Wasiat. Hanya pemilik (+ penerima akses darurat aktif). Tanpa otorisasi → 404 + audit.
 * Catatan ini bukan wasiat yang sah secara hukum (ditegaskan di UI).
 */
final class WillController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly WillService $wills,
        private readonly LegacyAccess $access,
        private readonly MembershipLookup $memberships,
        private readonly SharingLedger $ledger,
        private readonly Auditor $auditor,
    ) {}

    public function index(Request $request): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('documents.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $personId = $this->memberships->personIdForUser($userId);

        $rows = $this->wills->visibleTo($userId, $this->ledger->resourceIdsSharedWithUser('will', $userId))
            ->map(fn (Will $w) => [
                'id' => $w->id, 'title' => $w->title, 'status' => $w->status, 'mine' => $w->owner_person_id === $personId,
                'legacy' => $w->legacy_shareable, 'updated_at' => $w->updated_at,
            ])->all();

        return view('legacy::will.index', [
            'wills' => $rows,
            'canCreate' => $this->can('will.manage', ResourceContext::household($householdId)),
        ]);
    }

    public function create(): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('will.manage', ResourceContext::household($householdId));

        return view('legacy::will.create', ['documents' => $this->myDocumentVersions((string) auth()->id())]);
    }

    public function store(Request $request): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('will.manage', ResourceContext::household($householdId));
        $data = $this->validated($request) + $request->validate(['title' => ['required', 'string', 'max:200']]);

        $will = $this->wills->create((string) $request->user()->id, $request->boolean('personal') ? null : $householdId, $data['title'], $data, $request->boolean('legacy_shareable'));

        return redirect()->route('will.show', $will->id)->with('status', 'Catatan wasiat dibuat sebagai draf.');
    }

    public function show(Request $request, string $will): View
    {
        $model = $this->findViewable($request, $will);
        $userId = (string) $request->user()->id;
        $isOwner = $this->access->isOwnerPerson($userId, $model->owner_person_id);

        $this->wills->recordView($model, $userId);

        $versions = WillVersion::query()->where('will_id', $model->id)->orderByDesc('version_number')->get();
        $current = $versions->firstWhere('id', $model->current_version_id) ?? $versions->first();
        $beneficiaries = $current === null ? [] : $current->beneficiaries()->get();

        return view('legacy::will.show', [
            'will' => $model,
            'versions' => $versions,
            'current' => $current,
            'beneficiaries' => $beneficiaries,
            'isOwner' => $isOwner,
            'documents' => $isOwner ? $this->myDocumentVersions($userId) : [],
            'linkedDocument' => $this->linkedDocument($current?->document_version_id),
        ]);
    }

    public function storeVersion(Request $request, string $will): RedirectResponse
    {
        $model = $this->findViewable($request, $will);
        $this->wills->addVersion($model, (string) $request->user()->id, $this->validated($request));

        return redirect()->route('will.show', $model->id)->with('status', 'Versi baru disegel.');
    }

    public function activate(Request $request, string $will): RedirectResponse
    {
        $model = $this->findViewable($request, $will);
        $this->wills->activate($model, (string) $request->user()->id);

        return back()->with('status', 'Wasiat ditandai aktif.');
    }

    public function revoke(Request $request, string $will): RedirectResponse
    {
        $model = $this->findViewable($request, $will);
        $this->wills->revoke($model, (string) $request->user()->id);

        return back()->with('status', 'Wasiat dicabut.');
    }

    public function legacyShareable(Request $request, string $will): RedirectResponse
    {
        $model = $this->findViewable($request, $will);
        $this->wills->setLegacyShareable($model, (string) $request->user()->id, $request->boolean('legacy_shareable'));

        return back()->with('status', 'Pengaturan arsip warisan disimpan.');
    }

    private function findViewable(Request $request, string $id): Will
    {
        $this->authorizeFor('documents.view');
        $model = Will::query()->find($id);
        $userId = (string) $request->user()->id;
        if ($model === null || ! $this->access->canViewWill($userId, $model)) {
            if ($model !== null) {
                $this->auditor->record('will.access_denied', $model->household_id, 'will', $model->id, [], $userId);
            }
            abort(404);
        }

        return $model;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'content' => ['required', 'string', 'max:50000'],
            'change_note' => ['nullable', 'string', 'max:500'],
            'document_date' => ['nullable', 'date'],
            'document_version_id' => ['nullable', 'uuid'],
            'beneficiaries' => ['nullable', 'array', 'max:30'],
            'beneficiaries.*.name' => ['nullable', 'string', 'max:200'],
            'beneficiaries.*.share_percent' => ['nullable', 'numeric', 'between:0,100'],
            'beneficiaries.*.share_description' => ['nullable', 'string', 'max:500'],
            'beneficiaries.*.notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $data['beneficiaries'] = array_map(fn (array $b) => array_map(fn ($v) => is_scalar($v) ? (string) $v : null, $b), $data['beneficiaries'] ?? []);

        return $data;
    }

    /** @return array<string, string> id versi => judul dokumen (versi terbaru dokumen milik sendiri) */
    private function myDocumentVersions(string $userId): array
    {
        $personId = $this->memberships->personIdForUser($userId);
        if ($personId === null) {
            return [];
        }
        $out = [];
        foreach (Document::query()->where('owner_person_id', $personId)->whereNotNull('current_version_id')->orderBy('title')->get() as $d) {
            $out[(string) $d->current_version_id] = $d->title;
        }

        return $out;
    }

    /** @return array{document_id: string, version_id: string, title: string}|null */
    private function linkedDocument(?string $versionId): ?array
    {
        if ($versionId === null) {
            return null;
        }
        $version = DocumentVersion::query()->find($versionId);
        $doc = $version === null ? null : Document::query()->find($version->document_id);

        // Tautan unduh ditampilkan; pengunduhan tetap diotorisasi di DocumentController.
        return $doc === null || $version === null ? null : ['document_id' => $doc->id, 'version_id' => $version->id, 'title' => $doc->title];
    }
}
