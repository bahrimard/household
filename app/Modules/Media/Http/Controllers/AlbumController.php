<?php

declare(strict_types=1);

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Media\Application\AlbumService;
use App\Modules\Media\Application\MediaAccess;
use App\Modules\Media\Models\Album;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class AlbumController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly AlbumService $albums,
        private readonly MediaAccess $access,
    ) {}

    public function index(Request $request): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;

        $list = Album::query()->where('household_id', $householdId)->orderBy('name')->get()->map(function (Album $a) use ($userId) {
            $a->setAttribute('visible_count', $this->albums->visibleItems($userId, $a)->count());

            return $a;
        });

        return view('media::gallery.albums', ['albums' => $list, 'canUpload' => $this->access->canUpload($userId, $householdId)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.upload', ResourceContext::household($householdId));
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:2000']]);

        $album = $this->albums->create((string) $request->user()->id, $householdId, $data['name'], $data['description'] ?? null);

        return redirect()->route('gallery.albums.show', $album->id)->with('status', 'Album dibuat.');
    }

    public function show(Request $request, string $album): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $model = $this->find($householdId, $album);

        return view('media::gallery.album', [
            'album' => $model,
            'items' => $this->albums->visibleItems($userId, $model)->orderByRaw('COALESCE(media_assets.captured_at, media_assets.created_at) DESC')->paginate(48),
            'canEdit' => $this->albums->canEdit($userId, $model),
        ]);
    }

    public function addItem(Request $request, string $album): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.upload', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;
        $data = $request->validate(['asset_id' => ['required', 'uuid']]);
        $asset = MediaAsset::query()->where('household_id', $householdId)->whereKey($data['asset_id'])->first();
        abort_if($asset === null, 404);

        $this->albums->addItem($userId, $this->find($householdId, $album), $asset);

        return back()->with('status', 'Ditambahkan ke album.');
    }

    public function removeItem(Request $request, string $album, string $asset): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));
        $model = MediaAsset::query()->where('household_id', $householdId)->whereKey($asset)->firstOrFail();

        $this->albums->removeItem((string) $request->user()->id, $this->find($householdId, $album), $model);

        return back()->with('status', 'Dikeluarkan dari album.');
    }

    public function destroy(Request $request, string $album): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.view', ResourceContext::household($householdId));

        $this->albums->delete((string) $request->user()->id, $this->find($householdId, $album));

        return redirect()->route('gallery.albums')->with('status', 'Album dihapus.');
    }

    private function find(string $householdId, string $albumId): Album
    {
        return Album::query()->where('household_id', $householdId)->whereKey($albumId)->firstOrFail();
    }
}
