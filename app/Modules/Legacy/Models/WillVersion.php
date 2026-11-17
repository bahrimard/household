<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Versi wasiat IMUTABLE dan tersegel sejak dibuat. Isi terenkripsi.
 *
 * @property string $id
 * @property string $will_id
 * @property int $version_number
 * @property string $content
 * @property string|null $change_note
 * @property string|null $document_version_id
 */
class WillVersion extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $hidden = ['content'];

    protected function casts(): array
    {
        return ['content' => 'encrypted', 'change_note' => 'encrypted', 'sealed_at' => 'datetime', 'document_date' => 'date'];
    }

    /** @return HasMany<WillBeneficiary, $this> */
    public function beneficiaries(): HasMany
    {
        return $this->hasMany(WillBeneficiary::class);
    }
}
