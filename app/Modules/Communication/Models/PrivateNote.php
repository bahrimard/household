<?php

declare(strict_types=1);

namespace App\Modules\Communication\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Judul & isi terenkripsi (cast `encrypted`): atribut baru didekripsi saat DIAKSES, jadi controller
 * wajib memanggil Authorizer sebelum menyentuh `title`/`body`.
 *
 * @property string $id
 * @property string $owner_person_id
 * @property string|null $household_id
 * @property string $title
 * @property Carbon|null $updated_at
 * @property Carbon|null $created_at
 * @property string $body
 * @property string $classification
 * @property bool $pinned
 * @property string|null $passcode_hash
 */
class PrivateNote extends Model
{
    use HasUuids, SoftDeletes;

    protected $guarded = [];

    protected $hidden = ['passcode_hash', 'title', 'body'];

    protected function casts(): array
    {
        return ['title' => 'encrypted', 'body' => 'encrypted', 'pinned' => 'boolean'];
    }

    public function hasPasscode(): bool
    {
        return $this->passcode_hash !== null;
    }
}
