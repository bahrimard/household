<?php

declare(strict_types=1);

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Media\Application\ActivityService;
use App\Modules\Media\Application\AlbumService;
use App\Modules\Media\Application\MediaAccess;
use App\Modules\Media\Application\MediaService;
use App\Modules\Media\Application\MediaUploader;
use App\Modules\Media\Application\YouTubeUploads;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\Album;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\UploadJob;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Galeri (PRD §12.5): daftar/filter, unggah multi-file, detail, ubah, bagikan, hapus, YouTube. */
final class GalleryController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly MediaAccess $access,
        private readonly MediaService $media,
        private readonly PersonDirectory $people,
    ) {}

    public function index(Request $request, ActivityService $activities): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;

        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['photo', 'video', 'audio', 'document', 'other'])],
            'album' => ['nullable', 'uuid'],
            'person' => ['nullable', 'uuid'],
            'activity' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = $this->access->visibleQuery($userId, $householdId)
            ->when(! empty($f['q']), function ($q) use ($f) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], (string) $f['q']).'%';
                $q->where(fn ($w) => $w->where('media_assets.original_name', 'ilike', $like)->orWhere('media_assets.caption', 'ilike', $like));
            })
            ->when(! empty($f['type']), fn ($q) => $q->where('media_assets.type', $f['type']))
            ->when(! empty($f['album']), fn ($q) => $q->whereIn('media_assets.id', DB::table('album_items')->select('media_asset_id')->where('album_id', $f['album'])))
            ->when(! empty($f['person']), fn ($q) => $q->where('media_assets.owner_person_id', $f['person']))
            ->when(! empty($f['activity']), fn ($q) => $q->where('media_assets.activity_id', $f['activity']))
            ->when(! empty($f['from']), fn ($q) => $q->whereRaw('COALESCE(media_assets.captured_at, media_assets.created_at) >= ?', [$f['from'].' 00:00:00']))
            ->when(! empty($f['to']), fn ($q) => $q->whereRaw('COALESCE(media_assets.captured_at, media_assets.created_at) < ?', [CarbonImmutable::parse($f['to'])->addDay()->format('Y-m-d').' 00:00:00']));

        $items = $query->orderByRaw('COALESCE(media_assets.captured_at, media_assets.created_at) DESC')->paginate(48)->withQueryString();
        $canUpload = $this->access->canUpload($userId, $householdId);

        return view('media::gallery.index', [
            'items' => $items,
            'filters' => $f,
            'albums' => Album::query()->where('household_id', $householdId)->orderBy('name')->get(),
            'members' => collect($this->people->membersOf($householdId))->mapWithKeys(fn ($p) => [$p->id => $p->fullName])->all(),
            'activities' => $activities->visibleQuery($userId, $householdId)->orderByDesc('starts_on')->limit(100)->get(),
            'canUpload' => $canUpload,
            'householdId' => $householdId,
        ]);
    }

    public function upload(Request $request, MediaUploader $uploader, AlbumService $albums, ActivityService $activities): RedirectResponse|JsonResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.upload', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;

        $data = $request->validate([
            'files' => ['required_without:file', 'array', 'max:20'],
            'files.*' => ['file'],
            'file' => ['required_without:files', 'file'],
            'classification' => ['nullable', Rule::in(['shared', 'private', 'highly_sensitive'])],
            'activity_id' => ['nullable', 'uuid'],
            'album_id' => ['nullable', 'uuid'],
        ]);

        $personId = $this->access->personId($userId) ?? abort(403);
        $classification = DataClassification::from($data['classification'] ?? 'shared');

        $activityId = $data['activity_id'] ?? null;
        if ($activityId !== null) {
            $activity = $activities->find($userId, $householdId, $activityId);
            abort_if($activity === null || ! $activities->canManage($userId, $householdId), 404);
        }
        $album = null;
        if (! empty($data['album_id'])) {
            $album = Album::query()->where('household_id', $householdId)->whereKey($data['album_id'])->firstOrFail();
        }

        $files = $request->file('files') ?? [$request->file('file')];
        $uploaded = [];
        $errors = [];
        foreach ((array) $files as $file) {
            if ($file === null) {
                continue;
            }
            $name = $file->getClientOriginalName();
            try {
                $asset = $uploader->store($householdId, $personId, $userId, $file, $classification, $activityId);
                if ($asset->status === 'quarantined') {
                    $errors[] = ['name' => $name, 'message' => 'Berkas terdeteksi berbahaya dan dikarantina.', 'duplicate' => false];

                    continue;
                }
                if ($album !== null) {
                    $albums->addItem($userId, $album, $asset);
                }
                $uploaded[] = ['id' => $asset->id, 'name' => $asset->original_name];
            } catch (DomainRuleViolation $e) {
                $errors[] = ['name' => $name, 'message' => $e->getMessage(), 'duplicate' => $e->field === 'duplicate'];
            }
        }

        if ($request->expectsJson()) {
            return response()->json(['uploaded' => $uploaded, 'errors' => $errors], $uploaded === [] && $errors !== [] ? 422 : 200);
        }

        $redirect = back();
        if ($uploaded !== []) {
            $redirect->with('status', count($uploaded).' berkas diunggah.');
        }
        if ($errors !== []) {
            $redirect->withErrors(array_map(fn (array $e) => $e['name'].': '.$e['message'], $errors));
        }

        return $redirect;
    }

    public function show(Request $request, string $asset, ActivityService $activities, YouTubeUploads $youtube): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findVisible($userId, $householdId, $asset);
        $canManage = $this->access->canManage($userId, $model);

        $shares = DB::table('media_shares')->where('media_asset_id', $model->id)->get();
        $names = $this->people->findMany($shares->pluck('person_id')->map(fn ($v) => (string) $v)->all());

        return view('media::gallery.show', [
            'asset' => $model,
            'meta' => $model->metadata,
            'canManage' => $canManage,
            'canUpload' => $this->access->canUpload($userId, $householdId),
            'showGps' => $this->access->seesGps($userId, $model),
            'isOwner' => $this->access->isOwner($userId, $model),
            'albums' => Album::query()->where('household_id', $householdId)->orderBy('name')->get(),
            'inAlbums' => DB::table('album_items')->where('media_asset_id', $model->id)->pluck('album_id')->map(fn ($v) => (string) $v)->all(),
            'shares' => $canManage ? $shares : collect(),
            'shareNames' => $names,
            'members' => collect($this->people->membersOf($householdId))->reject(fn ($p) => $p->id === $model->owner_person_id)->mapWithKeys(fn ($p) => [$p->id => $p->fullName])->all(),
            'activity' => $model->activity_id === null ? null : ActivityRecord::query()->where('household_id', $householdId)->find($model->activity_id),
            'activities' => $canManage ? $activities->visibleQuery($userId, $householdId)->orderByDesc('starts_on')->limit(100)->get() : collect(),
            'links' => $model->externalLinks()->get(),
            'jobs' => $model->uploadJobs()->latest()->limit(5)->get(),
            'youtube' => ['available' => $youtube->available(), 'connected' => $youtube->connected($userId)],
        ]);
    }

    public function update(Request $request, string $asset): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findVisible($userId, $householdId, $asset);
        $data = $request->validate([
            'caption' => ['nullable', 'string', 'max:2000'],
            'classification' => ['required', Rule::in(['shared', 'private', 'highly_sensitive'])],
        ]);

        $this->media->update($userId, $model, $data['caption'] ?? null, DataClassification::from($data['classification']));

        return back()->with('status', 'Media diperbarui.');
    }

    public function destroy(Request $request, string $asset): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $this->media->delete($userId, $this->findVisible($userId, $householdId, $asset));

        return redirect()->route('gallery.index')->with('status', 'Media dihapus.');
    }

    public function share(Request $request, string $asset): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $data = $request->validate(['person_id' => ['required', 'uuid']]);

        $this->media->share($userId, $this->findVisible($userId, $householdId, $asset), $data['person_id']);

        return back()->with('status', 'Media dibagikan.');
    }

    public function unshare(Request $request, string $asset, string $share): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;

        $this->media->unshare($userId, $this->findVisible($userId, $householdId, $asset), $share);

        return back()->with('status', 'Berbagi dicabut.');
    }

    public function setActivity(Request $request, string $asset, ActivityService $activities): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findVisible($userId, $householdId, $asset);
        $data = $request->validate(['activity_id' => ['nullable', 'uuid']]);

        if (empty($data['activity_id'])) {
            if ($model->activity_id !== null) {
                $current = ActivityRecord::query()->where('household_id', $householdId)->find($model->activity_id);
                abort_if($current === null, 404);
                $activities->detachMedia($userId, $current, $model);
            }
        } else {
            $activity = $activities->find($userId, $householdId, $data['activity_id']) ?? abort(404);
            $activities->attachMedia($userId, $activity, $model);
        }

        return back()->with('status', 'Tautan aktivitas diperbarui.');
    }

    public function youtube(Request $request, string $asset, YouTubeUploads $youtube): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.upload', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->findVisible($userId, $householdId, $asset);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:5000'],
            'privacy' => ['required', Rule::in(YouTubeUploads::PRIVACIES)],
            'consent' => ['accepted'],
        ]);

        $youtube->enqueue($userId, $model, $data['title'], (string) ($data['description'] ?? ''), $data['privacy'], true);

        return back()->with('status', 'Unggahan ke YouTube dijadwalkan.');
    }

    public function retryJob(Request $request, string $job, YouTubeUploads $youtube): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $model = UploadJob::query()->where('household_id', $householdId)->whereKey($job)->firstOrFail();

        $youtube->retry((string) $request->user()->id, $model);

        return back()->with('status', 'Unggahan dijadwalkan ulang.');
    }

    private function findVisible(string $userId, string $householdId, string $assetId): MediaAsset
    {
        $asset = MediaAsset::query()->where('household_id', $householdId)->whereKey($assetId)->first();
        if ($asset === null || ! $this->access->canView($userId, $asset)) {
            abort(404);
        }

        return $asset;
    }
}
