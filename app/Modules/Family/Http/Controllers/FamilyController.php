<?php

declare(strict_types=1);

namespace App\Modules\Family\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Application\FamilyAccess;
use App\Modules\Family\Application\FamilyTreeBuilder;
use App\Modules\Family\Application\PersonService;
use App\Modules\Family\Application\RelationshipService;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Models\Household;
use App\Modules\Family\Models\Person;
use App\Modules\Family\Models\Relationship;
use App\Modules\Family\Models\RelationshipType;
use App\Modules\Reference\Contracts\ReferenceLookup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Person, relasi, pohon keluarga, dan linimasa (PRD §5). */
final class FamilyController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly MembershipLookup $memberships,
        private readonly FamilyAccess $access,
    ) {}

    public function index(Request $request): View
    {
        $id = $this->current->requireId();
        $this->authorizeFor('family.view', ResourceContext::household($id));

        $search = trim((string) $request->query('q', ''));
        $memberIds = DB::table('household_members')->where('household_id', $id)->where('status', 'active')->pluck('person_id');
        $people = Person::query()
            ->where(fn ($q) => $q->whereIn('id', $memberIds)->orWhere('created_by_user_id', $request->user()->id))
            ->when($search !== '', fn ($q) => $q->where('full_name', 'ilike', '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%'))
            ->orderBy('full_name')->limit(200)->get();

        // Ringkasan: hanya angka dan anggota rumah tangga aktif (data yang memang boleh dilihat peserta rumah tangga).
        $roleByPerson = DB::table('household_members as hm')->join('roles as r', 'r.id', '=', 'hm.role_id')
            ->where('hm.household_id', $id)->where('hm.status', 'active')->pluck('r.name', 'hm.person_id')->all();
        $rank = array_flip(['Pemilik Rumah Tangga', 'Administrator', 'Anggota', 'Anak/Tanggungan', 'Keluarga Besar/Eksternal']);
        $members = Person::query()->whereIn('id', $memberIds)->get()
            ->sortBy([
                fn ($a, $b) => ($rank[$roleByPerson[$a->id] ?? ''] ?? 9) <=> ($rank[$roleByPerson[$b->id] ?? ''] ?? 9),
                fn ($a, $b) => strcasecmp((string) data_get($a, 'full_name'), (string) data_get($b, 'full_name')),
            ])->values();
        $allIds = Person::query()
            ->where(fn ($q) => $q->whereIn('id', $memberIds)->orWhere('created_by_user_id', $request->user()->id))
            ->pluck('id');

        return view('family::persons.index', [
            'people' => $people,
            'search' => $search,
            'memberIds' => $memberIds->all(),
            'canManage' => $this->can('family.manage', ResourceContext::household($id)),
            'household' => Household::query()->find($id),
            'members' => $members,
            'roleByPerson' => $roleByPerson,
            'stats' => [
                'members' => $members->count(),
                'people' => $allIds->count(),
                'relationships' => Relationship::query()->whereIn('from_person_id', $allIds)->whereIn('to_person_id', $allIds)->where('status', 'active')->count(),
                'deceased' => $members->where('is_deceased', true)->count() + Person::query()->whereIn('id', $allIds->diff($memberIds))->where('is_deceased', true)->count(),
            ],
        ]);
    }

    /** Profil person (hanya baca). Detail pribadi hanya untuk diri sendiri, pembuat, atau satu rumah tangga. */
    public function show(Request $request, FamilyTreeBuilder $builder, string $person): View
    {
        $this->current->requireId();
        $userId = (string) $request->user()->id;
        abort_unless($this->access->canViewDetails($userId, $person), 403);

        $model = Person::query()->findOrFail($person);
        $tree = $builder->build($userId, $person, 1, 1);
        $root = $tree['descendants'] ?? ['spouses' => [], 'children' => [], 'others' => []];

        $households = DB::table('household_members as hm')->join('households as h', 'h.id', '=', 'hm.household_id')->join('roles as r', 'r.id', '=', 'hm.role_id')
            ->where('hm.person_id', $person)->where('hm.status', 'active')
            ->whereIn('hm.household_id', $this->memberships->activeHouseholdIdsForUser($userId))
            ->get(['h.name as household', 'r.name as role']);

        return view('family::persons.show', [
            'person' => $model,
            'parents' => $tree['ancestors'][1] ?? [],
            'spouses' => $root['spouses'],
            'children' => $root['children'],
            'others' => $root['others'],
            'households' => $households,
            'genderLabel' => $model->gender ? (app(ReferenceLookup::class)->valueOptions(ReferenceLookup::SET_GENDER)[$model->gender] ?? $model->gender) : null,
            'canEdit' => $this->access->canEdit($userId, $person),
            'canManage' => $this->can('family.manage', ResourceContext::household($this->current->requireId())),
        ]);
    }

    public function create(): View
    {
        $this->authorizeFor('family.manage', ResourceContext::household($this->current->requireId()));

        return view('family::persons.form', ['person' => new Person]);
    }

    public function store(Request $request, PersonService $service): RedirectResponse
    {
        $id = $this->current->requireId();
        $this->authorizeFor('family.manage', ResourceContext::household($id));
        $data = $this->validatedPerson($request);

        $person = $service->create((string) $request->user()->id, $data, $request->boolean('add_to_household') ? $id : null, (string) $request->input('role_key', 'member'));

        return redirect()->route('family.persons.show', $person->id)->with('status', 'Orang ditambahkan.');
    }

    public function edit(Request $request, string $person): View
    {
        abort_unless($this->access->canEdit((string) $request->user()->id, $person), 403);

        return view('family::persons.form', ['person' => Person::query()->findOrFail($person)]);
    }

    public function update(Request $request, string $person, PersonService $service): RedirectResponse
    {
        $service->update((string) $request->user()->id, $person, $this->validatedPerson($request));

        return redirect()->route('family.persons.show', $person)->with('status', 'Data orang diperbarui.');
    }

    public function tree(Request $request, FamilyTreeBuilder $builder, ?string $person = null): View
    {
        $id = $this->current->requireId();
        $this->authorizeFor('family.view', ResourceContext::household($id));
        $userId = (string) $request->user()->id;
        $personId = $person ?? $this->memberships->personIdForUser($userId);
        abort_if($personId === null, 404);

        $tree = $builder->build($userId, $personId, 3, 4, $request->query('type') ?: null);
        abort_if($tree === null, 403);

        $household = [];
        foreach (DB::table('household_members as hm')->join('households as h', 'h.id', '=', 'hm.household_id')
            ->where('hm.status', 'active')->whereIn('hm.household_id', $this->memberships->activeHouseholdIdsForUser($userId))
            ->get(['hm.person_id', 'h.name']) as $row) {
            $household[$row->person_id][] = $row->name;
        }

        return view('family::tree.show', [
            'tree' => $tree,
            'timeline' => $builder->timeline($userId, $personId),
            'households' => $household,
            'types' => RelationshipType::query()->whereNull('household_id')->orderBy('sort_order')->pluck('label', 'key')->all(),
            'typeFilter' => (string) $request->query('type', ''),
            'canEdit' => $this->access->canEdit($userId, $personId),
            'personId' => $personId,
        ]);
    }

    public function relationshipForm(Request $request): View
    {
        $id = $this->current->requireId();
        $this->authorizeFor('family.manage', ResourceContext::household($id));
        $userId = (string) $request->user()->id;

        $memberIds = DB::table('household_members')->where('household_id', $id)->where('status', 'active')->pluck('person_id');
        $people = Person::query()
            ->where(fn ($q) => $q->whereIn('id', $memberIds)->orWhere('created_by_user_id', $userId))
            ->orderBy('full_name')->pluck('full_name', 'id')->all();

        return view('family::relationships.form', [
            'people' => $people,
            'types' => RelationshipType::query()->whereNull('household_id')->orderBy('sort_order')->get(),
            'from' => $request->query('from'),
        ]);
    }

    public function storeRelationship(Request $request, RelationshipService $service): RedirectResponse
    {
        $this->authorizeFor('family.manage', ResourceContext::household($this->current->requireId()));
        $data = $request->validate([
            'from_person_id' => ['required', 'uuid'],
            'to_person_id' => ['required', 'uuid', 'different:from_person_id'],
            'relationship_type_id' => ['required', 'uuid'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $relationship = $service->create((string) $request->user()->id, $data['from_person_id'], $data['to_person_id'], $data['relationship_type_id'], $data);

        return redirect()->route('family.tree', $relationship->from_person_id)->with('status', 'Relasi ditambahkan.');
    }

    public function endRelationship(Request $request, string $relationship, RelationshipService $service): RedirectResponse
    {
        $data = $request->validate(['end_date' => ['required', 'date']]);
        $service->end((string) $request->user()->id, $relationship, $data['end_date']);

        return back()->with('status', 'Relasi diakhiri (riwayat tetap tersimpan).');
    }

    public function confirmRelationship(Request $request, string $relationship, RelationshipService $service): RedirectResponse
    {
        $service->confirm((string) $request->user()->id, $relationship);

        return back()->with('status', 'Relasi dikonfirmasi.');
    }

    public function disputeRelationship(Request $request, string $relationship, RelationshipService $service): RedirectResponse
    {
        $service->dispute((string) $request->user()->id, $relationship);

        return back()->with('status', 'Relasi ditandai disanggah.');
    }

    public function deleteRelationship(Request $request, string $relationship, RelationshipService $service): RedirectResponse
    {
        $service->delete((string) $request->user()->id, $relationship);

        return back()->with('status', 'Relasi dihapus.');
    }

    /** @return array<string, mixed> */
    private function validatedPerson(Request $request): array
    {
        return $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'nickname' => ['nullable', 'string', 'max:80'],
            'gender' => ['nullable', Rule::in(array_keys(app(ReferenceLookup::class)->valueOptions(ReferenceLookup::SET_GENDER)))],
            'birth_date' => ['nullable', 'date'],
            'death_date' => ['nullable', 'date', 'after_or_equal:birth_date'],
            'is_deceased' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'role_key' => ['nullable', Rule::in(['member', 'child', 'external'])],
        ]);
    }
}
