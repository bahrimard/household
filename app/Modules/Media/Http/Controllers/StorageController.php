<?php

declare(strict_types=1);

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Media\Application\MediaDisk;
use App\Modules\Media\Application\StorageProviderService;
use App\Modules\Media\Models\StorageProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Pengaturan penyimpanan (lokal / S3-kompatibel). Hanya media.manage. Rahasia tidak pernah ditampilkan. */
final class StorageController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly StorageProviderService $providers,
    ) {}

    public function index(MediaDisk $disks): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.manage', ResourceContext::household($householdId));

        return view('media::storage.index', [
            'providers' => StorageProvider::query()->where('household_id', $householdId)->orderBy('name')->get(),
            'defaultDisk' => $disks->defaultName(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.manage', ResourceContext::household($householdId));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(['local', 's3'])],
            'key' => ['nullable', 'string', 'max:200'], 'secret' => ['nullable', 'string', 'max:300'],
            'bucket' => ['nullable', 'string', 'max:200'], 'region' => ['nullable', 'string', 'max:60'], 'endpoint' => ['nullable', 'string', 'max:300'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        $this->providers->create((string) $request->user()->id, $householdId, $data['name'], $data['kind'], $data, $request->boolean('is_default'));

        return back()->with('status', 'Penyimpanan ditambahkan.');
    }

    public function makeDefault(Request $request, string $provider): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.manage', ResourceContext::household($householdId));

        $this->providers->setDefault((string) $request->user()->id, $this->find($householdId, $provider));

        return back()->with('status', 'Penyimpanan bawaan diubah.');
    }

    public function destroy(Request $request, string $provider): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('media.manage', ResourceContext::household($householdId));

        $this->providers->delete((string) $request->user()->id, $this->find($householdId, $provider));

        return back()->with('status', 'Penyimpanan dihapus.');
    }

    private function find(string $householdId, string $id): StorageProvider
    {
        return StorageProvider::query()->where('household_id', $householdId)->whereKey($id)->firstOrFail();
    }
}
