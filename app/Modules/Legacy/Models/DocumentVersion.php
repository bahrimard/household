<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Versi dokumen IMUTABLE (trigger forbid_mutation pada UPDATE/DELETE). Tidak punya updated_at.
 *
 * @property string $id
 * @property Carbon|null $created_at
 * @property string $document_id
 * @property int $version_number
 * @property string $storage_path
 * @property string $original_name
 * @property string $mime
 * @property int $size_bytes
 * @property string $sha256
 * @property int $chunk_count
 * @property string|null $change_note
 */
class DocumentVersion extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $hidden = ['storage_path'];

    protected function casts(): array
    {
        return ['original_name' => 'encrypted', 'change_note' => 'encrypted'];
    }
}
