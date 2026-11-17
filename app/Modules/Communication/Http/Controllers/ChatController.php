<?php

declare(strict_types=1);

namespace App\Modules\Communication\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Communication\Application\ConversationAccess;
use App\Modules\Communication\Application\ConversationService;
use App\Modules\Communication\Application\MessageService;
use App\Modules\Communication\Models\Conversation;
use App\Modules\Communication\Models\ConversationMember;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\UserDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Obrolan: daftar, percakapan, kirim/ubah/hapus pesan, polling, tanda baca (PRD §8.1). */
final class ChatController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly ConversationService $conversations,
        private readonly ConversationAccess $access,
        private readonly MessageService $messages,
        private readonly UserDirectory $users,
        private readonly PersonDirectory $people,
    ) {}

    public function index(Request $request): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('chat.use', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;

        // Sinkronkan percakapan rumah tangga dengan keanggotaan terkini (idempoten).
        $this->conversations->ensureHouseholdConversation($householdId);

        $unread = $this->messages->unreadByConversation($userId, $householdId);
        $rows = [];
        foreach (Conversation::query()->where('household_id', $householdId)
            ->whereIn('id', ConversationMember::query()->select('conversation_id')->where('user_id', $userId)->whereNull('left_at'))
            ->orderByDesc('last_message_at')->orderByDesc('created_at')->limit(100)->get() as $conversation) {
            if (! $this->access->allows($userId, $conversation)) {
                continue;
            }
            $rows[] = [
                'id' => $conversation->id,
                'title' => $this->titleFor($conversation, $userId),
                'type' => $conversation->type,
                'unread' => $unread[$conversation->id] ?? 0,
                'last_message_at' => $conversation->last_message_at,
            ];
        }

        $others = [];
        foreach ($this->people->membersOf($householdId) as $person) {
            if ($person->userId !== null && $person->userId !== $userId) {
                $others[$person->userId] = $person->fullName;
            }
        }

        return view('communication::chat.index', ['conversations' => $rows, 'others' => $others]);
    }

    public function store(Request $request): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('chat.use', ResourceContext::household($householdId));
        $userId = (string) $request->user()->id;

        $data = $request->validate([
            'type' => ['required', 'in:direct,group'],
            'user_id' => ['required_if:type,direct', 'nullable', 'uuid'],
            'title' => ['required_if:type,group', 'nullable', 'string', 'max:150'],
            'members' => ['required_if:type,group', 'nullable', 'array', 'max:50'],
            'members.*' => ['uuid'],
        ]);

        $conversation = $data['type'] === 'direct'
            ? $this->conversations->createDirect($userId, (string) $data['user_id'], $householdId)
            : $this->conversations->createGroup($userId, $householdId, (string) $data['title'], array_map('strval', $data['members'] ?? []));

        return redirect()->route('chat.show', $conversation->id);
    }

    public function show(Request $request, string $conversation): View
    {
        $model = $this->resolve($conversation);
        $userId = (string) $request->user()->id;
        $this->access->assert($userId, $model);
        $this->messages->markRead($model, $userId);

        $isGroupAdmin = $model->type === 'group' && ConversationMember::query()->where('conversation_id', $model->id)
            ->where('user_id', $userId)->whereNull('left_at')->where('role', 'admin')->exists();
        $memberNames = [];
        foreach ($this->users->findMany($this->access->activeMemberUserIds($model->id)) as $view) {
            $memberNames[] = $view->name;
        }
        $candidates = [];
        if ($isGroupAdmin) {
            $present = $this->access->activeMemberUserIds($model->id);
            foreach ($this->people->membersOf((string) $model->household_id) as $person) {
                if ($person->userId !== null && ! in_array($person->userId, $present, true)) {
                    $candidates[$person->userId] = $person->fullName;
                }
            }
        }

        return view('communication::chat.show', [
            'conversation' => $model,
            'title' => $this->titleFor($model, $userId),
            'memberNames' => $memberNames,
            'isGroupAdmin' => $isGroupAdmin,
            'candidates' => $candidates,
            'config' => [
                'messagesUrl' => route('chat.messages', $model->id),
                'sendUrl' => route('chat.send', $model->id),
                'readUrl' => route('chat.read', $model->id),
                'baseUrl' => route('chat.show', $model->id),
                'pollMs' => 4000,
            ],
        ]);
    }

    public function messages(Request $request, string $conversation): JsonResponse
    {
        $model = $this->resolve($conversation);
        $data = $request->validate([
            'after' => ['nullable', 'uuid'],
            'since' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $payload = $this->messages->poll($model, (string) $request->user()->id, $data['after'] ?? null, $data['since'] ?? null, (int) ($data['limit'] ?? MessageService::PAGE_SIZE));

        return response()->json($payload)->header('Cache-Control', 'no-store');
    }

    public function send(Request $request, string $conversation): JsonResponse|RedirectResponse
    {
        $model = $this->resolve($conversation);
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:'.MessageService::MAX_BODY],
            'reply_to_id' => ['nullable', 'uuid'],
            'attachment' => ['nullable', 'file', 'max:20480'],
        ]);

        $message = $this->messages->send($model, (string) $request->user()->id, (string) ($data['body'] ?? ''), $data['reply_to_id'] ?? null, $request->file('attachment'));

        return $request->expectsJson()
            ? response()->json(['id' => $message->id], 201)
            : redirect()->route('chat.show', $model->id);
    }

    public function update(Request $request, string $conversation, string $message): JsonResponse
    {
        $model = $this->resolve($conversation);
        $data = $request->validate(['body' => ['required', 'string', 'max:'.MessageService::MAX_BODY]]);
        $this->messages->edit($model, (string) $request->user()->id, $message, $data['body']);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, string $conversation, string $message): JsonResponse
    {
        $model = $this->resolve($conversation);
        $this->messages->delete($model, (string) $request->user()->id, $message);

        return response()->json(['ok' => true]);
    }

    public function read(Request $request, string $conversation): JsonResponse
    {
        $model = $this->resolve($conversation);
        $this->messages->markRead($model, (string) $request->user()->id);

        return response()->json(['ok' => true]);
    }

    public function unread(Request $request): JsonResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('chat.use', ResourceContext::household($householdId));
        $byConversation = $this->messages->unreadByConversation((string) $request->user()->id, $householdId);

        return response()->json(['total' => array_sum($byConversation), 'conversations' => $byConversation])->header('Cache-Control', 'no-store');
    }

    public function addMember(Request $request, string $conversation): RedirectResponse
    {
        $model = $this->resolve($conversation);
        $data = $request->validate(['user_id' => ['required', 'uuid']]);
        $this->conversations->addMember((string) $request->user()->id, $model, $data['user_id']);

        return back()->with('status', 'Anggota ditambahkan.');
    }

    public function leave(Request $request, string $conversation): RedirectResponse
    {
        $model = $this->resolve($conversation);
        $this->conversations->leave((string) $request->user()->id, $model);

        return redirect()->route('chat.index')->with('status', 'Anda keluar dari grup.');
    }

    /** Percakapan harus milik rumah tangga aktif (anti-IDOR); akses sebenarnya diperiksa ConversationAccess di layanan. */
    private function resolve(string $id): Conversation
    {
        $householdId = $this->current->requireId();
        $conversation = Conversation::query()->find($id);
        abort_if($conversation === null || $conversation->household_id !== $householdId, 404);
        $this->authorizeFor('chat.use', ResourceContext::household($householdId));

        return $conversation;
    }

    private function titleFor(Conversation $conversation, string $userId): string
    {
        if ($conversation->type !== 'direct') {
            return $conversation->title ?? 'Obrolan';
        }
        $others = array_values(array_diff($this->access->activeMemberUserIds($conversation->id), [$userId]));

        return $others === [] ? 'Percakapan' : ($this->users->find($others[0])->name ?? 'Percakapan');
    }
}
