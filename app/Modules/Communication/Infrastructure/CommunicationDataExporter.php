<?php

declare(strict_types=1);

namespace App\Modules\Communication\Infrastructure;

use App\Modules\Communication\Models\ConversationMember;
use App\Modules\Communication\Models\Message;
use App\Modules\Communication\Models\PrivateNote;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\PersonalDataExporter;

/** Ekspor data pribadi (PRD §16.3): pesan yang dikirim pengguna dan catatan miliknya (milik sendiri, jadi didekripsi). */
final class CommunicationDataExporter implements PersonalDataExporter
{
    public function key(): string
    {
        return 'communication';
    }

    public function export(string $userId): array
    {
        $personId = app(MembershipLookup::class)->personIdForUser($userId);

        return [
            'conversations' => ConversationMember::query()->where('user_id', $userId)->get(['conversation_id', 'role', 'joined_at', 'left_at'])->toArray(),
            'messages' => Message::query()->where('sender_user_id', $userId)->orderBy('id')->get()
                ->map(fn (Message $m) => [
                    'id' => $m->id, 'conversation_id' => $m->conversation_id, 'body' => $m->body,
                    'sent_at' => $m->created_at?->toIso8601String(), 'edited_at' => $m->edited_at?->toIso8601String(),
                ])->all(),
            'notes' => $personId === null ? [] : PrivateNote::query()->where('owner_person_id', $personId)->orderBy('created_at')->get()
                ->map(fn (PrivateNote $n) => [
                    'id' => $n->id, 'title' => $n->title, 'body' => $n->body, 'classification' => $n->classification,
                    'pinned' => $n->pinned, 'created_at' => $n->created_at?->toIso8601String(),
                ])->all(),
        ];
    }
}
