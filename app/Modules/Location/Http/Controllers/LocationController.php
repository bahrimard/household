<?php

declare(strict_types=1);

namespace App\Modules\Location\Http\Controllers;

use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Location\Application\ConsentService;
use App\Modules\Location\Application\EmergencyService;
use App\Modules\Location\Application\FamilyLocations;
use App\Modules\Location\Application\HistoryQuery;
use App\Modules\Location\Application\LocationAccess;
use App\Modules\Location\Application\LocationIngest;
use App\Modules\Location\Application\LocationOverview;
use App\Modules\Location\Application\SettingsService;
use App\Modules\Location\Application\SharingService;
use App\Modules\Location\Domain\ConsentRules;
use App\Modules\Location\Domain\ConsentText;
use App\Modules\Location\Domain\LocationScope;
use App\Modules\Location\Domain\RetentionPolicy;
use App\Modules\Location\Domain\ShareDuration;
use App\Modules\Location\Domain\SharePrecision;
use App\Modules\Location\Http\Requests\GrantConsentRequest;
use App\Modules\Location\Http\Requests\IngestRequest;
use App\Modules\Location\Http\Requests\SosRequest;
use App\Modules\Location\Http\Requests\StartShareRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Halaman /location (Keluarga Aman). Controller tipis: aturan ada di Application/Domain. */
final class LocationController
{
    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly LocationAccess $access,
    ) {}

    public function index(Request $request, LocationOverview $overview): View
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $this->access->assertCanShare($userId, $householdId);

        return view('location::index', $overview->build($userId, $householdId) + [
            'consentText' => ConsentText::text(),
            'consentDurations' => ConsentRules::durationOptions(),
            'shareDurations' => ShareDuration::options(),
            'scopes' => LocationScope::cases(),
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    /** JSON untuk penyegaran daftar lokasi di halaman (dibaca ulang dari DB: pencabutan langsung berlaku). */
    public function familyData(Request $request, FamilyLocations $family): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $locations = $family->forViewer($userId, $this->current->requireId());

        return response()->json(['data' => array_map(fn ($s) => $s->toArray(), $locations)]);
    }

    public function grant(GrantConsentRequest $request, ConsentService $consents): RedirectResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $days = ConsentRules::parseDurationDays($request->validated('duration'));

        $consents->grant(
            $userId, $householdId,
            (string) ($request->validated('subject_user_id') ?: $userId),
            (string) $request->validated('viewer_user_id'),
            $request->validated('scopes'),
            $days === null ? null : now()->addDays($days),
            $request->boolean('consent'),
        );

        return back()->with('status', 'Persetujuan disimpan. Anda dapat mencabutnya kapan saja.');
    }

    public function revoke(Request $request, string $permission, ConsentService $consents): RedirectResponse
    {
        $consents->revoke((string) $request->user()->getAuthIdentifier(), $this->current->requireId(), $permission);

        return back()->with('status', 'Persetujuan dicabut. Akses penerima berhenti seketika.');
    }

    public function startShare(StartShareRequest $request, SharingService $sharing): RedirectResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $this->access->assertCanShare($userId, $householdId);

        $sharing->start(
            $userId, $householdId,
            SharePrecision::parse($request->validated('precision')),
            ShareDuration::parse($request->validated('duration')),
            $request->boolean('save_history'),
        );

        return back()->with('status', 'Berbagi lokasi diaktifkan. Biarkan tab ini terbuka agar lokasi terus diperbarui.');
    }

    public function stopShare(Request $request, SharingService $sharing): RedirectResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $this->access->assertCanShare($userId, $householdId);
        $sharing->stop($userId, $householdId);

        return back()->with('status', 'Berbagi lokasi dihentikan.');
    }

    /** Titik lokasi dari `watchPosition` di tab yang terbuka. */
    public function ping(IngestRequest $request, LocationIngest $ingest): JsonResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $this->access->assertCanShare($userId, $householdId);

        return response()->json($ingest->ingest($userId, $householdId, $request->validated('records')));
    }

    public function sos(SosRequest $request, EmergencyService $emergency): RedirectResponse
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $result = $emergency->raise(
            $userId, $this->current->requireId(), (string) ($request->validated('kind') ?? 'sos'),
            $request->validated('latitude'), $request->validated('longitude'), $request->validated('message'), $request->idempotencyKey(),
        );

        $kind = $result['incident']->kind === 'sos' ? 'SOS terkirim' : 'Check-in terkirim';
        $who = $result['recipients'] === [] ? 'Belum ada kontak darurat yang Anda beri izin; atur di bagian Persetujuan.' : 'Kontak darurat: '.implode(', ', $result['recipients']).'.';

        return back()->with('status', "{$kind}. {$who}");
    }

    public function acknowledge(Request $request, string $incident, EmergencyService $emergency): RedirectResponse
    {
        $emergency->acknowledge((string) $request->user()->getAuthIdentifier(), $this->current->requireId(), $incident);

        return back()->with('status', 'Insiden ditandai sudah diterima.');
    }

    public function resolve(Request $request, string $incident, EmergencyService $emergency): RedirectResponse
    {
        $emergency->resolve((string) $request->user()->getAuthIdentifier(), $this->current->requireId(), $incident);

        return back()->with('status', 'Insiden ditandai selesai.');
    }

    public function history(Request $request, HistoryQuery $history, UserDirectory $users): View
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $data = $request->validate(['subject' => ['nullable', 'uuid'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $subject = (string) ($data['subject'] ?? $userId);

        $records = $history->forSubject(
            $userId, $subject, $householdId,
            isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : null,
            isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : null,
        );
        $subjectIds = $history->subjectsFor($userId, $householdId);

        return view('location::history', [
            'records' => $records,
            'subject' => $subject,
            'subjectName' => $users->find($subject)->name ?? 'Anggota',
            'subjects' => array_map(fn ($u) => $u->name, $users->findMany($subjectIds)),
            'isSelf' => $subject === $userId,
        ]);
    }

    public function updateSettings(Request $request, SettingsService $settings): RedirectResponse
    {
        $data = $request->validate([
            'retention_days' => ['required', 'integer', 'between:'.RetentionPolicy::MIN_DAYS.','.RetentionPolicy::MAX_DAYS],
            'subject_user_id' => ['nullable', 'uuid'],
        ]);
        $userId = (string) $request->user()->getAuthIdentifier();
        $settings->setRetention($userId, $this->current->requireId(), (string) ($data['subject_user_id'] ?? $userId), $data['retention_days']);

        return back()->with('status', 'Masa simpan riwayat lokasi disimpan.');
    }
}
