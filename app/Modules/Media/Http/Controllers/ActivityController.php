<?php

declare(strict_types=1);

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Media\Application\ActivityReport;
use App\Modules\Media\Application\ActivityService;
use App\Modules\Media\Application\LiveBroadcasts;
use App\Modules\Media\Application\MediaAccess;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaExternalLink;
use App\Modules\Planning\Contracts\EventDirectory;
use App\Shared\Support\PdfReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Aktivitas keluarga (PRD §12.4) dan laporan akhir (PRD §14.2). */
final class ActivityController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly ActivityService $activities,
        private readonly PersonDirectory $people,
        private readonly Auditor $auditor,
    ) {}

    public function index(Request $request): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $status = in_array($request->query('status'), array_keys(ActivityRecord::STATUSES), true) ? (string) $request->query('status') : null;

        $list = $this->activities->visibleQuery($userId, $householdId)
            ->when($status !== null, fn ($q) => $q->where('activity_records.status', $status))
            ->withCount(['assets as media_count'])
            ->orderByDesc('starts_on')->paginate(20)->withQueryString();

        return view('media::activities.index', [
            'items' => $list, 'status' => $status, 'canManage' => $this->activities->canManage($userId, $householdId),
        ]);
    }

    public function create(Request $request): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));

        return view('media::activities.form', ['activity' => null, 'members' => $this->members($householdId), 'selected' => [$this->people->personIdForUser((string) $request->user()->id)], 'householdToday' => $this->today()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));

        $activity = $this->activities->create((string) $request->user()->id, $householdId, $this->validated($request), (array) $request->input('participants', []));

        return redirect()->route('activities.show', $activity->id)->with('status', 'Aktivitas dibuat.');
    }

    public function show(Request $request, string $activity, ActivityReport $report, MediaAccess $mediaAccess): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->find($userId, $householdId, $activity);
        $canManage = $this->activities->canManage($userId, $householdId);

        return view('media::activities.show', $report->build($userId, $model) + [
            'canManage' => $canManage,
            'canDelete' => $this->activities->canDelete($userId, $model),
            'events' => $canManage && app()->bound(EventDirectory::class) ? app(EventDirectory::class)->linkable($userId, $householdId, 100) : [],
            'attachable' => $canManage ? MediaAsset::query()->where('household_id', $householdId)->whereNull('activity_id')->where('status', 'ready')
                ->whereIn('id', $mediaAccess->visibleQuery($userId, $householdId)->select('media_assets.id'))->orderByDesc('created_at')->limit(50)->get()
                ->filter(fn (MediaAsset $a) => $mediaAccess->canManage($userId, $a)) : collect(),
            'live' => app(LiveBroadcasts::class)->available(),
            'liveSecret' => session('live_ingest'),
        ]);
    }

    public function edit(Request $request, string $activity): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->find($userId, $householdId, $activity);

        return view('media::activities.form', [
            'activity' => $model, 'members' => $this->members($householdId),
            'selected' => DB::table('activity_participants')->where('activity_id', $model->id)->pluck('person_id')->map(fn ($v) => (string) $v)->all(),
        ]);
    }

    public function update(Request $request, string $activity): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->find($userId, $householdId, $activity);

        $this->activities->update($userId, $model, $this->validated($request), (array) $request->input('participants', []));

        return redirect()->route('activities.show', $model->id)->with('status', 'Aktivitas diperbarui.');
    }

    public function destroy(Request $request, string $activity): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;

        $this->activities->delete($userId, $this->find($userId, $householdId, $activity));

        return redirect()->route('activities.index')->with('status', 'Aktivitas dihapus.');
    }

    public function report(Request $request, string $activity, ActivityReport $report): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->find($userId, $householdId, $activity);

        $this->auditor->record('activity.report_generated', $householdId, 'activity', $model->id, ['format' => 'html'], $userId);

        return view('media::activities.report', $report->build($userId, $model));
    }

    public function reportPdf(Request $request, string $activity, ActivityReport $report): Response
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->find($userId, $householdId, $activity);

        $this->auditor->record('activity.report_generated', $householdId, 'activity', $model->id, ['format' => 'pdf'], $userId);

        return PdfReport::download('media::activities.report-pdf', $report->build($userId, $model), 'laporan-aktivitas-'.Str::slug($model->title ?: 'aktivitas').'.pdf');
    }

    public function attachMedia(Request $request, string $activity): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $data = $request->validate(['asset_id' => ['required', 'uuid']]);
        $asset = MediaAsset::query()->where('household_id', $householdId)->whereKey($data['asset_id'])->firstOrFail();

        $this->activities->attachMedia($userId, $this->find($userId, $householdId, $activity), $asset);

        return back()->with('status', 'Media ditautkan.');
    }

    public function detachMedia(Request $request, string $activity, string $asset): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = MediaAsset::query()->where('household_id', $householdId)->whereKey($asset)->firstOrFail();

        $this->activities->detachMedia($userId, $this->find($userId, $householdId, $activity), $model);

        return back()->with('status', 'Media dilepas dari aktivitas.');
    }

    public function storePlace(Request $request, string $activity): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'lat' => ['nullable', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $this->activities->addPlace($userId, $this->find($userId, $householdId, $activity), $data['name'], isset($data['lat']) ? (string) $data['lat'] : null, isset($data['lng']) ? (string) $data['lng'] : null);

        return back()->with('status', 'Tempat ditambahkan.');
    }

    public function destroyPlace(Request $request, string $activity, string $place): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;

        $this->activities->removePlace($userId, $this->find($userId, $householdId, $activity), $place);

        return back()->with('status', 'Tempat dihapus.');
    }

    public function linkEvent(Request $request, string $activity): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $data = $request->validate(['event_id' => ['nullable', 'uuid']]);

        $this->activities->linkEvent($userId, $this->find($userId, $householdId, $activity), $data['event_id'] ?? null);

        return back()->with('status', 'Tautan acara diperbarui.');
    }

    public function startLive(Request $request, string $activity, LiveBroadcasts $live): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->find($userId, $householdId, $activity);
        $data = $request->validate(['title' => ['required', 'string', 'max:100'], 'privacy' => ['required', Rule::in(['private', 'unlisted', 'public'])]]);

        [, $broadcast] = $live->start($userId, $model, $data['title'], $data['privacy']);

        // Kunci stream hanya ditampilkan sekali (flash) dan tidak disimpan.
        return back()->with('status', 'Siaran langsung dibuat.')->with('live_ingest', ['url' => $broadcast->ingestUrl, 'key' => $broadcast->streamKey]);
    }

    public function endLive(Request $request, string $activity, string $link, LiveBroadcasts $live): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('activities.manage', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->find($userId, $householdId, $activity);
        $linkModel = MediaExternalLink::query()->where('household_id', $householdId)->where('activity_id', $model->id)->whereKey($link)->firstOrFail();

        $live->end($userId, $model, $linkModel);

        return back()->with('status', 'Siaran diakhiri.');
    }

    /** Tanggal hari ini di zona waktu rumah tangga aktif (bawaan formulir). */
    private function today(): string
    {
        return CarbonImmutable::now($this->current->view()->timezone ?? 'UTC')->format('Y-m-d');
    }

    private function find(string $userId, string $householdId, string $id): ActivityRecord
    {
        return $this->activities->find($userId, $householdId, $id) ?? abort(404);
    }

    /** @return array<string, string> */
    private function members(string $householdId): array
    {
        return collect($this->people->membersOf($householdId))->mapWithKeys(fn ($p) => [$p->id => $p->fullName])->all();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::in(array_keys(ActivityRecord::KINDS))],
            'description' => ['nullable', 'string', 'max:5000'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'status' => ['required', Rule::in(array_keys(ActivityRecord::STATUSES))],
            'participants' => ['sometimes', 'array', 'max:100'],
            'participants.*' => ['uuid'],
        ]);
    }
}
