<?php

declare(strict_types=1);

namespace App\Modules\Family\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 */
class Relationship extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'confirmed_at' => 'datetime'];
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'from_person_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'to_person_id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(RelationshipType::class, 'relationship_type_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && ($this->end_date === null || $this->end_date->isFuture() || $this->end_date->isToday());
    }
}
