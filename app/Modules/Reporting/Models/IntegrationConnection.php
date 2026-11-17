<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $user_id
 * @property string $provider
 * @property ?string $access_token
 * @property ?string $refresh_token
 * @property list<string> $scopes
 */
class IntegrationConnection extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    public function isExpiringSoon(int $seconds = 60): bool
    {
        return $this->expires_at === null || $this->expires_at->lte(now()->addSeconds($seconds));
    }
}
