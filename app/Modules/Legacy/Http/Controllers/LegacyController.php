<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Legacy\Application\ArchiveService;
use App\Modules\Legacy\Application\EmergencyAccessService;
use App\Modules\Legacy\Application\LegacyContactService;
use App\Modules\Legacy\Domain\EmergencyAccessRules as Rules;
use App\Modules\Legacy\Models\EmergencyAccessRequest;
use App\Modules\Legacy\Models\LegacyContact;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Kontak legacy, permintaan akses darurat (masuk/keluar), jejak, dan arsip warisan (PRD §9.3-9.4). */
final class LegacyController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly LegacyContactService $contacts,
        private readonly EmergencyAccessService $emergency,
        private readonly ArchiveService $archive,
        private readonly MembershipLookup $memberships,
        private readonly UserDirectory $users,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeLegacy();
        $userId = (string) $request->user()->id;
        $personId = $this->memberships->personIdForUser($userId);

        $myContacts = $this->contacts->forOwner($userId);
        $contactNames = $this->users->findMany($myContacts->pluck('contact_user_id')->filter()->map(fn ($v) => (string) $v)->all());

        $incoming = $personId === null ? collect() : EmergencyAccessRequest::query()->where('owner_person_id', $personId)->orderByDesc('requested_at')->limit(50)->get();
        $requesterNames = $this->users->findMany($incoming->pluck('requester_user_id')->map(fn ($v) => (string) $v)->all());

        $asContact = $this->contacts->asContact($userId);
        $outgoing = EmergencyAccessRequest::query()->where('requester_user_id', $userId)->orderByDesc('requested_at')->limit(50)->get();
        $ownerNames = $this->users->findMany($asContact->pluck('owner_user_id')->filter()->map(fn ($v) => (string) $v)->all());

        return view('legacy::legacy.index', [
            'contacts' => $myContacts->map(fn (LegacyContact $c) => [
                'id' => $c->id, 'name' => $contactNames[(string) $c->contact_user_id]->name ?? 'Pengguna', 'role' => $c->role,
                'policy' => $c->activation_policy, 'wait' => $c->waiting_period_days, 'days' => $c->access_days, 'scope' => $c->scope,
            ])->all(),
            'incoming' => $incoming->map(fn (EmergencyAccessRequest $r) => [
                'id' => $r->id, 'requester' => $requesterNames[$r->requester_user_id]->name ?? 'Pengguna', 'status' => $r->status,
                'reason' => $r->reason, 'wait_until' => $r->wait_until, 'access_expires_at' => $r->access_expires_at,
            ])->all(),
            'asContact' => $asContact->map(fn (LegacyContact $c) => [
                'id' => $c->id, 'owner' => $ownerNames[(string) $c->owner_user_id]->name ?? 'Pemilik', 'role' => $c->role, 'wait' => $c->waiting_period_days,
            ])->all(),
            'outgoing' => $outgoing->map(fn (EmergencyAccessRequest $r) => [
                'id' => $r->id, 'status' => $r->status, 'wait_until' => $r->wait_until, 'access_expires_at' => $r->access_expires_at,
            ])->all(),
            'roles' => ['trustee' => 'Wali amanah (trustee)', 'executor' => 'Pelaksana (executor)', 'emergency' => 'Kontak darurat'],
            'policies' => [Rules::POLICY_AUTO => 'Otomatis setelah masa tunggu bila tidak ditolak', Rules::POLICY_MANUAL => 'Hanya dengan persetujuan saya'],
            'scopes' => ['all' => 'Dokumen dan wasiat', 'documents' => 'Dokumen saja', 'wills' => 'Wasiat saja'],
        ]);
    }

    public function storeContact(Request $request): RedirectResponse
    {
        $this->authorizeLegacy();
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'in:trustee,executor,emergency'],
            'activation_policy' => ['required', 'in:auto_after_wait,manual_approval'],
            'waiting_period_days' => ['required', 'integer', 'between:1,90'],
            'access_days' => ['required', 'integer', 'between:1,365'],
            'scope' => ['required', 'in:all,documents,wills'],
        ]);

        $this->contacts->designate((string) $request->user()->id, $data['email'], $data['role'], $data['activation_policy'], (int) $data['waiting_period_days'], (int) $data['access_days'], $data['scope']);

        return back()->with('status', 'Kontak ditunjuk dan diberi tahu.');
    }

    public function revokeContact(Request $request, string $contact): RedirectResponse
    {
        $this->authorizeLegacy();
        $this->contacts->revoke($contact, (string) $request->user()->id);

        return back()->with('status', 'Penunjukan dicabut.');
    }

    public function requestAccess(Request $request): RedirectResponse
    {
        $this->authorizeLegacy();
        $data = $request->validate([
            'contact_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'scope' => ['nullable', 'in:all,documents,wills'],
        ]);

        $this->emergency->request((string) $request->user()->id, $data['contact_id'], $data['reason'], $data['scope'] ?? null);

        return back()->with('status', 'Permintaan diajukan. Pemilik diberi tahu dan dapat menolaknya selama masa tunggu.');
    }

    public function deny(Request $request, string $emergency): RedirectResponse
    {
        $this->authorizeLegacy();
        $this->emergency->deny($emergency, (string) $request->user()->id);

        return back()->with('status', 'Permintaan ditolak.');
    }

    public function approve(Request $request, string $emergency): RedirectResponse
    {
        $this->authorizeLegacy();
        $this->emergency->approveByOwner($emergency, (string) $request->user()->id);

        return back()->with('status', 'Akses sementara diberikan.');
    }

    public function cancel(Request $request, string $emergency): RedirectResponse
    {
        $this->authorizeLegacy();
        $this->emergency->cancel($emergency, (string) $request->user()->id);

        return back()->with('status', 'Permintaan dibatalkan.');
    }

    public function trail(Request $request): View
    {
        $this->authorizeLegacy();
        $events = $this->emergency->trailFor((string) $request->user()->id);
        $names = $this->users->findMany(array_values(array_unique(array_filter(array_column($events, 'actor_user_id')))));

        return view('legacy::legacy.trail', [
            'events' => array_map(fn (array $e) => $e + ['actor' => $e['actor_user_id'] === null ? 'Sistem' : ($names[$e['actor_user_id']]->name ?? 'Pengguna')], $events),
            'labels' => [
                'requested' => 'Permintaan diajukan', 'owner_notified' => 'Pemilik diberi tahu', 'denied' => 'Ditolak pemilik',
                'approved' => 'Disetujui pemilik', 'auto_approved' => 'Disetujui otomatis setelah masa tunggu', 'cancelled' => 'Dibatalkan pemohon',
                'expired' => 'Akses berakhir', 'closed' => 'Ditutup', 'document_released' => 'Dokumen dibuka', 'will_released' => 'Wasiat dibuka',
                'resource_unshared' => 'Berbagi dihentikan',
            ],
        ]);
    }

    public function archive(Request $request): View
    {
        $this->authorizeLegacy();
        $userId = (string) $request->user()->id;

        return view('legacy::legacy.archive', $this->archive->forUser($userId) + ['grants' => $this->archive->activeGrantsFor($userId)]);
    }

    private function authorizeLegacy(): void
    {
        $this->authorizeFor('legacy.manage', ResourceContext::household($this->current->requireId()));
    }
}
