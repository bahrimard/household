<?php

declare(strict_types=1);

namespace App\Modules\Communication\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Isi pesan terenkripsi at-rest (PRD §16.2: percakapan privat = data sangat sensitif).
 *
 * @property string $id
 * @property Carbon|null $created_at
 * @property string $conversation_id
 * @property string|null $sender_user_id
 * @property string|null $reply_to_id
 * @property string $body
 */
class Message extends Model
{
    use HasUuids, SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'edited_at' => 'datetime'];
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MessageAttachment::class);
    }
}
