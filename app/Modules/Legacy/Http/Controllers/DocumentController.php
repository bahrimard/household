<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Legacy\Application\DocumentService;
use App\Modules\Legacy\Application\LegacyAccess;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\DocumentVersion;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Dokumen. Tanpa otorisasi → 404 (keberadaan dokumen tidak bocor) dan percobaan dicatat di audit.
 * Berkas hanya dilayani lewat metode download (otorisasi + Auditor::fileAccess), tidak pernah dari URL publik.
 */
final class DocumentController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly DocumentService $documents,
        private readonly LegacyAccess $access,
        private readonly MembershipLookup $memberships,
        private readonly PersonDirectory $people,
        private readonly UserDirectory $users,
        private readonly Auditor $auditor,
    ) {}

    public function index(Request $request): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('documents.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $personId = $this->memberships->personIdForUser($userId);

        $rows = $this->documents->visibleTo($userId, $householdId)->map(fn (Document $d) => [
            'id' => $d->id, 'title' => $d->title, 'category' => $d->category, 'classification' => $d->classification,
            'mine' => $d->owner_person_id === $personId, 'legacy' => $d->legacy_shareable, 'updated_at' => $d->updated_at,
        ])->all();

        return view('legacy::documents.index', [
            'documents' => $rows,
            'canUpload' => $this->can('documents.upload', ResourceContext::household($householdId)),
        ]);
    }

    public function create(): View
    {
        $this->authorizeFor('documents.upload', ResourceContext::household($this->current->requireId()));

        return view('legacy::documents.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('documents.upload', ResourceContext::household($householdId));
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'category' => ['required', 'in:'.implode(',', DocumentService::CATEGORIES)],
            'classification' => ['nullable', 'in:'.implode(',', DocumentService::CLASSIFICATIONS)],
            'change_note' => ['nullable', 'string', 'max:500'],
            'file' => ['required', 'file', 'max:20480'],
        ]);

        $document = $this->documents->create((string) $request->user()->id, $request->boolean('personal') ? null : $householdId, [
            'title' => $data['title'], 'category' => $data['category'],
            'classification' => $data['classification'] ?? 'highly_sensitive',
            'legacy_shareable' => $request->boolean('legacy_shareable'),
            'change_note' => $data['change_note'] ?? null,
        ], $request->file('file'));

        return redirect()->route('documents.show', $document->id)->with('status', 'Dokumen diunggah dan dienkripsi.');
    }

    public function show(Request $request, string $document): View
    {
        $model = $this->findViewable($request, $document);
        $userId = (string) $request->user()->id;
        $isOwner = $this->access->isOwnerPerson($userId, $model->owner_person_id);

        $versions = DocumentVersion::query()->where('document_id', $model->id)->orderByDesc('version_number')->get()
            ->map(fn (DocumentVersion $v) => [
                'id' => $v->id, 'number' => $v->version_number, 'name' => $v->original_name, 'mime' => $v->mime,
                'size' => $v->size_bytes, 'note' => $v->change_note, 'created_at' => $v->created_at, 'sha256' => $v->sha256,
            ])->all();

        return view('legacy::documents.show', [
            'document' => $model,
            'versions' => $versions,
            'isOwner' => $isOwner,
            'canManage' => $this->access->canManageDocument($userId, $model),
            'shares' => $isOwner ? $this->decorateShares($this->documents->activeShares($model, $userId)) : [],
            'candidates' => $isOwner ? $this->shareCandidates($userId) : [],
            'categories' => DocumentService::CATEGORIES,
        ]);
    }

    public function storeVersion(Request $request, string $document): RedirectResponse
    {
        $model = $this->findViewable($request, $document);
        $data = $request->validate(['file' => ['required', 'file', 'max:20480'], 'change_note' => ['nullable', 'string', 'max:500']]);
        $this->documents->addVersion($model, (string) $request->user()->id, $request->file('file'), $data['change_note'] ?? null);

        return redirect()->route('documents.show', $model->id)->with('status', 'Versi baru diunggah.');
    }

    public function update(Request $request, string $document): RedirectResponse
    {
        $model = $this->findViewable($request, $document);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'category' => ['required', 'in:'.implode(',', DocumentService::CATEGORIES)],
            'classification' => ['nullable', 'in:'.implode(',', DocumentService::CLASSIFICATIONS)],
        ]);
        $this->documents->update($model, (string) $request->user()->id, [
            'title' => $data['title'], 'category' => $data['category'],
            'classification' => $data['classification'] ?? $model->classification,
            'legacy_shareable' => $request->boolean('legacy_shareable'),
        ]);

        return back()->with('status', 'Dokumen diperbarui.');
    }

    public function destroy(Request $request, string $document): RedirectResponse
    {
        $model = $this->findViewable($request, $document);
        $this->documents->delete($model, (string) $request->user()->id);

        return redirect()->route('documents.index')->with('status', 'Dokumen dihapus.');
    }

    public function share(Request $request, string $document): RedirectResponse
    {
        $model = $this->findViewable($request, $document);
        $data = $request->validate([
            'user_id' => ['required', 'uuid'],
            'days' => ['nullable', 'integer', 'min:0', 'max:'.DocumentService::MAX_SHARE_DAYS],
            'hours' => ['nullable', 'integer', 'min:0', 'max:24'],
        ]);
        $expires = CarbonImmutable::now()->addDays((int) ($data['days'] ?? 7))->addHours((int) ($data['hours'] ?? 0));
        $this->documents->share($model, (string) $request->user()->id, $data['user_id'], $expires);

        return back()->with('status', 'Dokumen dibagikan sementara (hanya baca).');
    }

    public function revokeShare(Request $request, string $document, string $policy): RedirectResponse
    {
        $model = $this->findViewable($request, $document);
        $this->documents->revokeShare($model, (string) $request->user()->id, $policy);

        return back()->with('status', 'Berbagi dicabut.');
    }

    public function download(Request $request, string $document, string $version): StreamedResponse
    {
        $model = $this->findExisting($request, $document);
        $userId = (string) $request->user()->id;

        try {
            $file = $this->documents->openVersion($userId, $model, $version);
        } catch (AuthorizationException) {
            abort(404);   // penolakan sudah dicatat oleh layanan (audit + file_access_logs)
        }

        $name = $file->original_name;

        return response()->streamDownload(function () use ($file) {
            foreach ($this->documents->contents($file) as $chunk) {
                echo $chunk;
            }
        }, $name, [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->size_bytes,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], 'attachment');
    }

    /** Dokumen ada dan berada pada lingkup rumah tangga yang benar (tanpa memeriksa izin). */
    private function findExisting(Request $request, string $id): Document
    {
        $this->authorizeFor('documents.view');
        $model = Document::query()->find($id);
        if ($model === null || ! $this->access->householdScopeAdmits((string) $request->user()->id, $model->household_id, $this->current->id())) {
            abort(404);
        }

        return $model;
    }

    /** Dokumen ada, lingkup benar, dan pengguna boleh melihatnya; selain itu 404 + audit percobaan. */
    private function findViewable(Request $request, string $id): Document
    {
        $model = $this->findExisting($request, $id);
        $userId = (string) $request->user()->id;
        if (! $this->access->canViewDocument($userId, $model)) {
            $this->auditor->record('document.access_denied', $model->household_id, 'document', $model->id, [], $userId);
            abort(404);
        }

        return $model;
    }

    /**
     * @param  list<object>  $shares
     * @return list<array{id: string, name: string, expires_at: ?string}>
     */
    private function decorateShares(array $shares): array
    {
        $names = $this->users->findMany(array_map(fn ($s) => (string) $s->grantee_id, $shares));

        return array_map(fn ($s) => [
            'id' => (string) $s->id,
            'name' => isset($names[(string) $s->grantee_id]) ? $names[(string) $s->grantee_id]->name : 'Pengguna',
            'expires_at' => $s->expires_at,
        ], $shares);
    }

    /** @return array<string, string> */
    private function shareCandidates(string $userId): array
    {
        $householdId = $this->current->id();
        $out = [];
        if ($householdId !== null) {
            foreach ($this->people->membersOf($householdId) as $person) {
                if ($person->userId !== null && $person->userId !== $userId) {
                    $out[$person->userId] = $person->fullName;
                }
            }
        }

        return $out;
    }
}
