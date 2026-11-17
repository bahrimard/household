<?php

declare(strict_types=1);

namespace App\Modules\Communication\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Communication\Models\Conversation;
use App\Modules\Communication\Models\ConversationMember;
use App\Modules\Communication\Models\Message;
use App\Modules\Communication\Models\MessageAttachment;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Media\Contracts\MediaLibrary;
use App\Modules\Media\Data\MediaView;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Kirim, ubah, hapus, baca, dan polling pesan. Setiap metode memeriksa akses percakapan terkini. */
final class MessageService
{
    public const MAX_BODY = 4000;

    public const PAGE_SIZE = 50;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly MembershipLookup $memberships,
        private readonly UserDirectory $users,
        private readonly Auditor $auditor,
    ) {}

    public function send(Conversation $conversation, string $userId, string $body, ?string $replyToId = null, ?UploadedFile $file = null): Message
    {
        $this->access->assert($userId, $conversation);

        $body = trim($body);
        if ($body === '' && $file === null) {
            throw new DomainRuleViolation('Pesan tidak boleh kosong.', 'body');
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            throw new DomainRuleViolation('Pesan terlalu panjang (maks. '.self::MAX_BODY.' karakter).', 'body');
        }
        if ($replyToId !== null && ! Message::query()->where('conversation_id', $conversation->id)->whereKey($replyToId)->exists()) {
            throw new DomainRuleViolation('Pesan yang dibalas tidak ditemukan pada percakapan ini.', 'reply_to_id');
        }

        $media = $file === null ? null : $this->storeAttachment($conversation, $userId, $file);

        return DB::transaction(function () use ($conversation, $userId, $body, $replyToId, $media) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'sender_user_id' => $userId,
                'reply_to_id' => $replyToId,
                'body' => $body,
            ]);
            if ($media !== null) {
                MessageAttachment::query()->create([
                    'message_id' => $message->id,
                    'media_asset_id' => $media->id,
                    'file_name' => $media->originalName,
                    'mime' => $media->mime,
                    'size_bytes' => $media->size,
                ]);
            }
            Conversation::query()->whereKey($conversation->id)->update(['last_message_at' => now()]);
            // Pengirim otomatis dianggap sudah membaca sampai pesannya sendiri.
            ConversationMember::query()->where('conversation_id', $conversation->id)->where('user_id', $userId)->whereNull('left_at')
                ->update(['last_read_at' => now(), 'last_read_message_id' => $message->id]);

            return $message;
        });
    }

    public function edit(Conversation $conversation, string $userId, string $messageId, string $body): Message
    {
        $this->access->assert($userId, $conversation);
        $message = $this->ownMessage($conversation, $userId, $messageId);

        $body = trim($body);
        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw new DomainRuleViolation('Pesan wajib diisi (maks. '.self::MAX_BODY.' karakter).', 'body');
        }

        $message->forceFill(['body' => $body, 'edited_at' => now()])->save();
        // Jejak audit tanpa isi pesan (PRD §8.1: pengeditan dengan metadata audit).
        $this->auditor->record('chat.message_edited', $conversation->household_id, 'message', $message->id, ['conversation_id' => $conversation->id], $userId);

        return $message;
    }

    /** Hapus lunak; isi dikosongkan agar tidak tersisa di database. */
    public function delete(Conversation $conversation, string $userId, string $messageId): void
    {
        $this->access->assert($userId, $conversation);
        $message = $this->ownMessage($conversation, $userId, $messageId);

        $message->forceFill(['body' => ''])->save();
        $message->delete();
        $this->auditor->record('chat.message_deleted', $conversation->household_id, 'message', $message->id, ['conversation_id' => $conversation->id], $userId);
    }

    public function markRead(Conversation $conversation, string $userId): void
    {
        $this->access->assert($userId, $conversation);
        $latest = Message::withTrashed()->where('conversation_id', $conversation->id)->orderByDesc('id')->value('id');
        ConversationMember::query()->where('conversation_id', $conversation->id)->where('user_id', $userId)->whereNull('left_at')
            ->update(['last_read_at' => now(), 'last_read_message_id' => $latest, 'updated_at' => now()]);
    }

    /**
     * Polling: pesan baru setelah id `$after` (UUIDv7 berurutan waktu) dan pesan yang diubah/dihapus sejak `$since`.
     * Tanpa `$after` mengembalikan halaman terbaru (naik).
     *
     * @return array{messages: list<array<string, mixed>>, updated: list<array<string, mixed>>, server_time: string}
     */
    public function poll(Conversation $conversation, string $userId, ?string $after = null, ?string $since = null, int $limit = self::PAGE_SIZE): array
    {
        $this->access->assert($userId, $conversation);
        $limit = max(1, min($limit, 100));
        $serverTime = Carbon::now()->utc()->format('Y-m-d\TH:i:s.u\Z');

        $query = Message::query()->where('conversation_id', $conversation->id);
        if ($after !== null && Str::isUuid($after)) {
            $new = $query->where('id', '>', $after)->orderBy('id')->limit($limit)->get();
        } else {
            $new = $query->orderByDesc('id')->limit($limit)->get()->reverse()->values();
        }

        $updated = collect();
        if ($since !== null) {
            try {
                $sinceAt = Carbon::parse($since)->subSeconds(2);
            } catch (Throwable) {
                $sinceAt = null;
            }
            if ($sinceAt !== null) {
                $newIds = $new->pluck('id')->all();
                $updated = Message::withTrashed()->where('conversation_id', $conversation->id)
                    ->where(fn ($q) => $q->where('edited_at', '>', $sinceAt)->orWhere('deleted_at', '>', $sinceAt))
                    ->whereNotIn('id', $newIds)
                    ->orderBy('id')->limit(200)->get();
            }
        }

        $all = $new->concat($updated);
        $names = $this->names($all->pluck('sender_user_id')->filter()->unique()->values()->all());
        $replies = $this->replySnippets($all);
        $files = $this->attachmentsFor($all->pluck('id')->all());

        return [
            'messages' => $new->map(fn (Message $m) => $this->present($m, $userId, $names, $replies, $files))->all(),
            'updated' => $updated->map(fn (Message $m) => $this->present($m, $userId, $names, $replies, $files))->all(),
            'server_time' => $serverTime,
        ];
    }

    /**
     * Jumlah pesan belum dibaca per percakapan yang BISA diakses pengguna pada rumah tangga ini.
     *
     * @return array<string, int>
     */
    public function unreadByConversation(string $userId, string $householdId): array
    {
        $rows = DB::table('conversation_members as cm')
            ->join('conversations as c', 'c.id', '=', 'cm.conversation_id')
            ->leftJoin('messages as m', function ($join) {
                $join->on('m.conversation_id', '=', 'cm.conversation_id')
                    ->whereRaw('m.sender_user_id IS DISTINCT FROM cm.user_id')
                    ->whereNull('m.deleted_at')
                    ->whereRaw('(cm.last_read_message_id IS NULL OR m.id > cm.last_read_message_id)');
            })
            ->where('cm.user_id', $userId)->whereNull('cm.left_at')->where('c.household_id', $householdId)
            ->groupBy('cm.conversation_id')
            ->selectRaw('cm.conversation_id as conversation_id, COUNT(m.id) as unread')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $conversation = Conversation::query()->find($row->conversation_id);
            if ($conversation !== null && $this->access->allows($userId, $conversation)) {
                $out[(string) $row->conversation_id] = (int) $row->unread;
            }
        }

        return $out;
    }

    public function totalUnread(string $userId, string $householdId): int
    {
        return array_sum($this->unreadByConversation($userId, $householdId));
    }

    private function ownMessage(Conversation $conversation, string $userId, string $messageId): Message
    {
        $message = Message::query()->where('conversation_id', $conversation->id)->find($messageId);
        if ($message === null) {
            throw new DomainRuleViolation('Pesan tidak ditemukan.');
        }
        if ($message->sender_user_id !== $userId) {
            throw new AuthorizationException('Anda hanya dapat mengubah atau menghapus pesan Anda sendiri.');
        }

        return $message;
    }

    private function storeAttachment(Conversation $conversation, string $userId, UploadedFile $file): MediaView
    {
        if (! app()->bound(MediaLibrary::class)) {
            throw new DomainRuleViolation('Lampiran belum tersedia.', 'attachment');
        }
        $personId = $this->memberships->personIdForUser($userId);
        if ($personId === null) {
            throw new DomainRuleViolation('Akun Anda belum memiliki identitas person.');
        }

        // Dibagikan ke rumah tangga (Shared): hak akses unduh lewat modul Media mengikuti keanggotaan rumah tangga.
        return app(MediaLibrary::class)->store((string) $conversation->household_id, $personId, $userId, $file, DataClassification::Shared);
    }

    /** @param  list<string>  $userIds
     * @return array<string, string> */
    private function names(array $userIds): array
    {
        $out = [];
        foreach ($this->users->findMany($userIds) as $id => $view) {
            $out[(string) $id] = $view->name;
        }

        return $out;
    }

    /** @param  Collection<int, Message>  $messages
     * @return array<string, array{id: string, snippet: string}> */
    private function replySnippets($messages): array
    {
        $ids = $messages->pluck('reply_to_id')->filter()->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Message::withTrashed()->whereIn('id', $ids)->get() as $m) {
            $out[$m->id] = ['id' => $m->id, 'snippet' => $m->trashed() ? '(pesan dihapus)' : Str::limit($m->body, 80)];
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $names
     * @param  array<string, array{id: string, snippet: string}>  $replies
     * @param  array<string, list<array<string, mixed>>>  $files
     * @return array<string, mixed>
     */
    private function present(Message $m, string $viewerId, array $names, array $replies, array $files): array
    {
        $deleted = $m->trashed();

        return [
            'id' => $m->id,
            'sender_user_id' => $m->sender_user_id,
            'sender_name' => $m->sender_user_id !== null ? ($names[$m->sender_user_id] ?? 'Anggota') : 'Anggota',
            'mine' => $m->sender_user_id === $viewerId,
            'body' => $deleted ? null : $m->body,
            'deleted' => $deleted,
            'edited' => $m->edited_at !== null,
            'reply_to' => $m->reply_to_id !== null ? ($replies[$m->reply_to_id] ?? null) : null,
            'attachments' => $deleted ? [] : ($files[$m->id] ?? []),
            'created_at' => $m->created_at?->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * @param  list<string>  $messageIds
     * @return array<string, list<array<string, mixed>>>
     */
    private function attachmentsFor(array $messageIds): array
    {
        $out = [];
        if ($messageIds === []) {
            return $out;
        }
        foreach (MessageAttachment::query()->whereIn('message_id', $messageIds)->orderBy('id')->get() as $a) {
            $out[(string) $a->message_id][] = [
                'id' => $a->id, 'media_asset_id' => $a->media_asset_id, 'name' => $a->file_name, 'mime' => $a->mime, 'size' => (int) $a->size_bytes,
            ];
        }

        return $out;
    }
}
