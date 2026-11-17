<?php

declare(strict_types=1);

namespace App\Modules\Planning\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $user_id
 * @property string|null $household_id
 * @property string $type
 * @property string $title
 * @property string $body
 * @property array<string, mixed>|null $data
 * @property string|null $url
 * @property CarbonImmutable|null $read_at
 * @property CarbonImmutable $created_at
 */
class AppNotification extends Model
{
    use HasUuids;

    protected $table = 'notifications';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'array', 'read_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** URL aman untuk ditautkan: hanya jalur relatif internal (mencegah open redirect/javascript:). */
    public function safeUrl(): ?string
    {
        $url = (string) $this->url;

        return str_starts_with($url, '/') && ! str_starts_with($url, '//') && ! str_contains($url, '\\') ? $url : null;
    }
}
