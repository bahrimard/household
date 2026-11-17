<?php

declare(strict_types=1);

namespace App\Modules\Family\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Application\HouseholdService;
use App\Modules\Family\Application\InvitationService;
use App\Modules\Family\Application\ManagedAccountService;
use App\Modules\Family\Application\MemberService;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Models\Household;
use App\Modules\Family\Models\HouseholdInvitation;
use App\Modules\Family\Models\HouseholdMember;
use App\Modules\Family\Models\Person;
use App\Modules\Family\Models\RelationshipType;
use App\Modules\Reference\Contracts\ReferenceLookup;
use App\Modules\Reference\Contracts\RegionDirectory;
use App\Modules\Reference\Data\RegionView;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class HouseholdController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly MembershipLookup $memberships,
        private readonly ReferenceLookup $reference,
        private readonly RegionDirectory $regions,
    ) {}

    public function create(): View
    {
        return view('family::households.create', [
            'countries' => $this->countryOptions(),
            'currencies' => $this->currencyOptions(),
        ]);
    }

    public function store(Request $request, HouseholdService $service): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'address' => ['nullable', 'string', 'max:500'],
            'postal_code' => ['nullable', 'string', 'max:16'],
            'regional' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'country_code' => ['required', 'alpha', 'size:2', $this->knownCountry()],
            'base_currency' => ['required', 'alpha', 'size:3', $this->usableCurrency()],
            'timezone' => ['required', 'timezone:all', $this->knownTimezone()],
        ] + $this->regionRules());

        $household = $service->create((string) $request->user()->id, $data);
        $this->current->switchTo($household->id);

        return redirect()->route('dashboard')->with('status', 'Rumah tangga dibuat.');
    }

    public function switch(Request $request): RedirectResponse
    {
        $request->validate(['household_id' => ['required', 'uuid']]);
        $this->current->switchTo((string) $request->input('household_id'));

        return back();
    }

    public function show(): View
    {
        $id = $this->current->requireId();
        $this->authorizeFor('household.view', ResourceContext::household($id));

        $household = Household::query()->findOrFail($id);
        $members = HouseholdMember::query()->with('person')->where('household_id', $id)->where('status', 'active')->get();
        $roles = DB::table('roles')->pluck('name', 'key')->all();
        $roleByMember = DB::table('household_members as hm')->join('roles as r', 'r.id', '=', 'hm.role_id')
            ->where('hm.household_id', $id)->pluck('r.key', 'hm.id')->all();
        // Urutan tetap: peran dulu (pemilik di atas), lalu nama. Tanpa ini urutan baris bergeser tiap ada UPDATE.
        $rank = array_flip(['owner', 'admin', 'member', 'child', 'external']);
        $members = $members->sortBy([
            fn ($a, $b) => ($rank[$roleByMember[$a->id] ?? 'member'] ?? 9) <=> ($rank[$roleByMember[$b->id] ?? 'member'] ?? 9),
            fn ($a, $b) => strcasecmp((string) data_get($a, 'person.full_name'), (string) data_get($b, 'person.full_name')),
        ])->values();
        $userId = (string) auth()->id();

        $canInvite = $this->can('members.invite', ResourceContext::household($id));
        $invitations = $canInvite
            ? HouseholdInvitation::query()->where('household_id', $id)->whereIn('status', ['pending', 'awaiting_approval'])->latest()->get()
            : collect();

        $deepest = $household->village_code ?? $household->district_code ?? $household->regency_code ?? $household->province_code;

        return view('family::households.show', [
            'household' => $household,
            'countries' => $this->countryOptions(),
            'regionLabel' => $deepest === null ? null : $this->regions->path($deepest)?->label(),
            'members' => $members,
            'roles' => $roles,
            'roleByMember' => $roleByMember,
            'myRole' => $this->memberships->roleKeyFor($userId, $id),
            'myPersonId' => $this->memberships->personIdForUser($userId),
            'canManage' => $this->can('household.manage', ResourceContext::household($id)),
            'canInvite' => $canInvite,
            'canManageMembers' => $this->can('members.manage', ResourceContext::household($id)),
            'invitations' => $invitations,
            'relationshipOptions' => $this->relationshipOptions(),
            'people' => Person::query()->whereIn('id', $members->pluck('person_id'))->orderBy('full_name')->pluck('full_name', 'id')->all(),
        ]);
    }

    public function edit(): View
    {
        $id = $this->current->requireId();
        $this->authorizeFor('household.manage', ResourceContext::household($id));

        $household = Household::query()->findOrFail($id);
        $deepest = $household->village_code ?? $household->district_code ?? $household->regency_code ?? $household->province_code;

        return view('family::households.edit', [
            'household' => $household,
            'countries' => $this->countryOptions(),
            'regionLabel' => $deepest === null ? null : $this->regions->path($deepest)?->label(),
        ]);
    }

    public function update(Request $request, HouseholdService $service): RedirectResponse
    {
        $id = $this->current->requireId();
        $this->authorizeFor('household.manage', ResourceContext::household($id));

        $current = Household::query()->findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'address' => ['nullable', 'string', 'max:500'],
            'postal_code' => ['nullable', 'string', 'max:16'],
            'regional' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'country_code' => ['required', 'alpha', 'size:2', $this->knownCountry($current->country_code)],
            'timezone' => ['required', 'timezone:all', $this->knownTimezone($current->timezone)],
        ] + $this->regionRules());
        $service->update($current, $data, (string) $request->user()->id);

        return redirect()->route('household.show')->with('status', 'Data rumah tangga disimpan.');
    }

    public function changeRole(Request $request, string $member, MemberService $service): RedirectResponse
    {
        $id = $this->current->requireId();
        $this->authorizeFor('members.manage', ResourceContext::household($id));
        $data = $request->validate(['role_key' => ['required', Rule::in(MemberService::ASSIGNABLE_ROLES)]]);

        $row = HouseholdMember::query()->with('person')->where('household_id', $id)->where('status', 'active')->findOrFail($member);
        $changed = $service->changeRole($id, $member, $data['role_key'], (string) $request->user()->id, (string) $this->memberships->roleKeyFor((string) $request->user()->id, $id));

        // Selalu kembali ke halaman rumah tangga (bukan back()), supaya tidak mendarat di halaman lain bila Referer berubah.
        $label = DB::table('roles')->where('key', $data['role_key'])->value('name');
        $personName = (string) data_get($row, 'person.full_name');

        return redirect()->route('household.show')->with('status', $changed
            ? "Peran {$personName} diubah menjadi {$label}."
            : "Peran {$personName} sudah {$label}, tidak ada yang diubah.");
    }

    public function removeMember(Request $request, string $member, MemberService $service): RedirectResponse
    {
        $id = $this->current->requireId();
        $userId = (string) $request->user()->id;
        $row = HouseholdMember::query()->where('household_id', $id)->findOrFail($member);
        $self = $row->person_id === $this->memberships->personIdForUser($userId);

        if (! $self) {
            $this->authorizeFor('members.manage', ResourceContext::household($id));
        }
        $service->remove($id, $member, $userId, (string) $this->memberships->roleKeyFor($userId, $id), $self);

        return $self ? redirect()->route('dashboard')->with('status', 'Anda telah keluar dari rumah tangga.') : back()->with('status', 'Anggota dikeluarkan.');
    }

    public function invite(Request $request, InvitationService $service): RedirectResponse
    {
        $id = $this->current->requireId();
        $this->authorizeFor('members.invite', ResourceContext::household($id));
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:190'],
            'role_key' => ['required', Rule::in(MemberService::ASSIGNABLE_ROLES)],
            'relationship' => ['nullable', 'string', 'max:120'],
            'relationship_person_id' => ['nullable', 'uuid'],
        ]);

        $relationship = [];
        if (! empty($data['relationship']) && ! empty($data['relationship_person_id'])) {
            [$typeId, $as] = array_pad(explode('|', $data['relationship']), 2, null);
            $relationship = ['relationship_type_id' => $typeId, 'relationship_person_id' => $data['relationship_person_id'], 'relationship_as' => $as];
        }

        $userId = (string) $request->user()->id;
        [, $token] = $service->invite($id, $userId, (string) $this->memberships->roleKeyFor($userId, $id), $data['email'], $data['role_key'], $relationship);

        // Tautan yang sama dengan isi email ditampilkan sekali agar bisa dibagikan lewat WhatsApp dsb. (disimpan hanya di flash sesi).
        return back()->with('status', 'Undangan dikirim ke email. Tautannya juga bisa disalin dan dibagikan langsung.')
            ->with('invitation_link', route('invitations.show', $token));
    }

    public function approveInvitation(Request $request, string $invitation, InvitationService $service): RedirectResponse
    {
        $id = $this->current->requireId();
        $this->authorizeFor('members.manage', ResourceContext::household($id));
        $service->approve($id, $invitation, (string) $request->user()->id);

        return back()->with('status', 'Keanggotaan disetujui.');
    }

    public function rejectInvitation(Request $request, string $invitation, InvitationService $service): RedirectResponse
    {
        $id = $this->current->requireId();
        $this->authorizeFor('members.manage', ResourceContext::household($id));
        $service->reject($id, $invitation, (string) $request->user()->id);

        return back()->with('status', 'Permintaan ditolak.');
    }

    public function revokeInvitation(Request $request, string $invitation, InvitationService $service): RedirectResponse
    {
        $id = $this->current->requireId();
        $this->authorizeFor('members.invite', ResourceContext::household($id));
        $service->revoke($id, $invitation, (string) $request->user()->id);

        return back()->with('status', 'Undangan dicabut.');
    }

    public function createChild(Request $request, ManagedAccountService $service): RedirectResponse
    {
        $id = $this->current->requireId();
        $this->authorizeFor('family.manage', ResourceContext::household($id));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:10'],
            'birth_date' => ['required', 'date', 'before:today'],
        ]);
        $service->createChildAccount($id, (string) $request->user()->id, $data['name'], $data['email'], $data['password'], $data['birth_date']);

        return back()->with('status', 'Akun anak dibuat dan dikelola oleh Anda sebagai wali.');
    }

    /** @return array<string, string> "typeId|from|to" => label */
    private function relationshipOptions(): array
    {
        $options = [];
        foreach (RelationshipType::query()->whereNull('household_id')->orderBy('sort_order')->get() as $t) {
            if ($t->is_symmetric) {
                $options[$t->id.'|from'] = "Undangan adalah {$t->label} saya";
            } else {
                $options[$t->id.'|from'] = "Undangan adalah {$t->label} dari saya";
                $options[$t->id.'|to'] = "Undangan adalah {$t->inverse_label} dari saya";
            }
        }

        return $options;
    }

    /**
     * Bentuk kode wilayah dicek di sini; keberadaan dan rantainya dicek HouseholdAddress (satu pintu untuk web dan jalur lain).
     *
     * @return array<string, list<string>>
     */
    private function regionRules(): array
    {
        $rule = ['nullable', 'string', 'regex:'.RegionView::CODE_PATTERN];

        return ['province_code' => $rule, 'regency_code' => $rule, 'district_code' => $rule, 'village_code' => $rule];
    }

    /** Nilai yang sudah tersimpan tetap diterima walau kelak dinonaktifkan di data acuan. */
    private function knownCountry(?string $current = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($current): void {
            $v = strtoupper((string) $value);
            if ($v !== strtoupper((string) $current) && $this->reference->country($v) === null) {
                $fail('Negara tidak dikenal.');
            }
        };
    }

    private function usableCurrency(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $currency = $this->reference->currency((string) $value);
            if ($currency === null || $currency->kind !== 'currency') {
                $fail('Mata uang tidak dikenal (gunakan kode ISO 4217 yang masih berlaku).');
            }
        };
    }

    private function knownTimezone(?string $current = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($current): void {
            if ($value !== $current && ! $this->reference->timezoneExists((string) $value)) {
                $fail('Zona waktu tidak ada pada daftar zona waktu IANA.');
            }
        };
    }

    /** @return array<string, string> Indonesia di awal, sisanya urut nama */
    private function countryOptions(): array
    {
        $options = [];
        foreach ($this->reference->countries() as $country) {
            $options[$country->alpha2] = $country->nameId;
        }
        if (isset($options['ID'])) {
            $options = ['ID' => $options['ID']] + $options;
        }

        return $options;
    }

    /** @return array<string, string> */
    private function currencyOptions(): array
    {
        $options = [];
        foreach ($this->reference->currencies() as $currency) {
            $options[$currency->code] = $currency->code.' · '.$currency->nameId;
        }
        if (isset($options['IDR'])) {
            $options = ['IDR' => $options['IDR']] + $options;
        }

        return $options;
    }
}
