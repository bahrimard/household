<?php

declare(strict_types=1);

namespace App\Modules\Communication\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Communication\Application\NoteService;
use App\Modules\Communication\Domain\NoteRules;
use App\Modules\Communication\Models\PrivateNote;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\UserDirectory;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Catatan rahasia. Tanpa otorisasi → 404 (tidak membocorkan keberadaan catatan) dan percobaan dicatat di audit.
 * Judul/isi tidak disentuh sebelum otorisasi lulus.
 */
final class NoteController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly NoteService $notes,
        private readonly Auditor $auditor,
        private readonly UserDirectory $users,
        private readonly PersonDirectory $people,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeFor('notes.use');
        $userId = (string) $request->user()->id;

        $own = $this->notes->ownedBy($userId)->map(fn (PrivateNote $n) => [
            'id' => $n->id,
            // Catatan berpasscode disembunyikan judulnya sampai dibuka.
            'title' => $n->hasPasscode() ? null : $n->title,
            'locked' => $n->hasPasscode(),
            'pinned' => $n->pinned,
            'classification' => $n->classification,
            'updated_at' => $n->updated_at,
        ])->all();

        $shared = $this->notes->sharedWith($userId)->map(fn (PrivateNote $n) => [
            'id' => $n->id, 'title' => $n->title, 'updated_at' => $n->updated_at,
        ])->all();

        return view('communication::notes.index', ['own' => $own, 'shared' => $shared]);
    }

    public function create(): View
    {
        $this->authorizeFor('notes.use');

        return view('communication::notes.form', ['note' => null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeFor('notes.use');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:20000'],
            'classification' => ['nullable', 'in:private,highly_sensitive'],
            'passcode' => ['nullable', 'string', 'max:100'],
            'personal' => ['nullable', 'boolean'],
        ]);

        $householdId = $request->boolean('personal') ? null : $this->current->id();
        $note = $this->notes->create((string) $request->user()->id, $householdId, [
            'title' => $data['title'], 'body' => (string) ($data['body'] ?? ''),
            'classification' => $data['classification'] ?? 'private',
        ], $data['passcode'] ?? null);

        // Pemilik yang baru membuat catatan berpasscode tidak perlu membuka kunci lagi.
        if ($note->hasPasscode()) {
            $this->markUnlocked($note);
        }

        return redirect()->route('notes.show', $note->id)->with('status', 'Catatan disimpan.');
    }

    public function show(Request $request, string $note): View
    {
        $model = $this->findReadable($request, $note);
        $userId = (string) $request->user()->id;
        $isOwner = $this->notes->isOwner($userId, $model);

        if ($isOwner && $model->hasPasscode() && ! $this->isUnlocked($model)) {
            return view('communication::notes.locked', ['noteId' => $model->id]);
        }

        $this->notes->recordView($model, $userId);

        return view('communication::notes.show', [
            'note' => $model,
            'isOwner' => $isOwner,
            'shares' => $isOwner ? $this->decorateShares($this->notes->activeShares($model, $userId)) : [],
            'candidates' => $isOwner ? $this->shareCandidates($userId) : [],
            'minShare' => NoteRules::MIN_SHARE_MINUTES,
            'defaultDays' => NoteRules::DEFAULT_SHARE_DAYS,
        ]);
    }

    public function edit(Request $request, string $note): View
    {
        $model = $this->findOwned($request, $note);
        abort_if($model->hasPasscode() && ! $this->isUnlocked($model), 403, 'Buka kunci catatan terlebih dahulu.');

        return view('communication::notes.form', ['note' => $model]);
    }

    public function update(Request $request, string $note): RedirectResponse
    {
        $model = $this->findOwned($request, $note);
        abort_if($model->hasPasscode() && ! $this->isUnlocked($model), 403, 'Buka kunci catatan terlebih dahulu.');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:20000'],
            'classification' => ['nullable', 'in:private,highly_sensitive'],
            'passcode' => ['nullable', 'string', 'max:100'],
            'remove_passcode' => ['nullable', 'boolean'],
        ]);

        $this->notes->update($model, (string) $request->user()->id, [
            'title' => $data['title'], 'body' => (string) ($data['body'] ?? ''),
            'classification' => $data['classification'] ?? $model->classification,
        ], $data['passcode'] ?? null, $request->boolean('remove_passcode'));

        return redirect()->route('notes.show', $model->id)->with('status', 'Catatan diperbarui.');
    }

    public function destroy(Request $request, string $note): RedirectResponse
    {
        $model = $this->findOwned($request, $note);
        abort_if($model->hasPasscode() && ! $this->isUnlocked($model), 403, 'Buka kunci catatan terlebih dahulu.');
        $this->notes->delete($model, (string) $request->user()->id);

        return redirect()->route('notes.index')->with('status', 'Catatan dihapus.');
    }

    public function pin(Request $request, string $note): RedirectResponse
    {
        $model = $this->findOwned($request, $note);
        $this->notes->togglePin($model, (string) $request->user()->id);

        return back();
    }

    public function unlock(Request $request, string $note): RedirectResponse
    {
        $model = $this->findOwned($request, $note);
        $data = $request->validate(['passcode' => ['required', 'string', 'max:100']]);

        if (! $this->notes->unlock($model, (string) $request->user()->id, $data['passcode'])) {
            return back()->withErrors(['passcode' => 'Passcode salah.']);
        }
        $this->markUnlocked($model);

        return redirect()->route('notes.show', $model->id);
    }

    public function lock(Request $request, string $note): RedirectResponse
    {
        $model = $this->findOwned($request, $note);
        $request->session()->forget('notes.unlocked.'.$model->id);

        return redirect()->route('notes.index');
    }

    public function share(Request $request, string $note): RedirectResponse
    {
        $model = $this->findOwned($request, $note);
        abort_if($model->hasPasscode() && ! $this->isUnlocked($model), 403, 'Buka kunci catatan terlebih dahulu.');
        $data = $request->validate([
            'user_id' => ['required', 'uuid'],
            'days' => ['nullable', 'integer', 'min:0', 'max:'.NoteRules::MAX_SHARE_DAYS],
            'hours' => ['nullable', 'integer', 'min:0', 'max:24'],
        ]);

        $expires = (new DateTimeImmutable)
            ->modify('+'.((int) ($data['days'] ?? NoteRules::DEFAULT_SHARE_DAYS)).' days')
            ->modify('+'.((int) ($data['hours'] ?? 0)).' hours');
        $this->notes->share($model, (string) $request->user()->id, $data['user_id'], $expires);

        return back()->with('status', 'Catatan dibagikan sementara.');
    }

    public function revokeShare(Request $request, string $note, string $policy): RedirectResponse
    {
        $model = $this->findOwned($request, $note);
        $this->notes->revokeShare($model, (string) $request->user()->id, $policy);

        return back()->with('status', 'Berbagi dicabut.');
    }

    /** Pemilik atau penerima berbagi aktif; selain itu 404 + audit percobaan. */
    private function findReadable(Request $request, string $id): PrivateNote
    {
        $this->authorizeFor('notes.use');
        $note = PrivateNote::query()->find($id);
        $userId = (string) $request->user()->id;
        if ($note === null || ! $this->notes->canRead($userId, $note)) {
            $this->denied($note, $userId);
        }

        return $note;
    }

    private function findOwned(Request $request, string $id): PrivateNote
    {
        $this->authorizeFor('notes.use');
        $note = PrivateNote::query()->find($id);
        $userId = (string) $request->user()->id;
        if ($note === null || ! $this->notes->isOwner($userId, $note)) {
            $this->denied($note, $userId);
        }

        return $note;
    }

    private function denied(?PrivateNote $note, string $userId): never
    {
        if ($note !== null) {
            $this->auditor->record('note.access_denied', $note->household_id, 'private_note', $note->id, [], $userId);
        }
        abort(404);
    }

    private function isUnlocked(PrivateNote $note): bool
    {
        $until = (int) session('notes.unlocked.'.$note->id, 0);

        return $until > time();
    }

    private function markUnlocked(PrivateNote $note): void
    {
        session()->put('notes.unlocked.'.$note->id, time() + NoteRules::UNLOCK_MINUTES * 60);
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

    /** @return array<string, string> user id => nama (anggota rumah tangga aktif selain pemilik) */
    private function shareCandidates(string $userId): array
    {
        $householdId = $this->current->id();
        if ($householdId === null) {
            return [];
        }
        $out = [];
        foreach ($this->people->membersOf($householdId) as $person) {
            if ($person->userId !== null && $person->userId !== $userId) {
                $out[$person->userId] = $person->fullName;
            }
        }

        return $out;
    }
}
