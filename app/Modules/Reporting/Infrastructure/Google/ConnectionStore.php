<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

use App\Modules\Reporting\Models\IntegrationConnection;

/** Akses baca koneksi Google aktif milik pengguna. */
final class ConnectionStore
{
    public function active(string $userId): ?IntegrationConnection
    {
        /** @var IntegrationConnection|null $connection */
        $connection = IntegrationConnection::query()->where('user_id', $userId)->where('provider', 'google')->whereNull('revoked_at')->first();

        return $connection;
    }

    public function hasScope(string $userId, string $scope): bool
    {
        return $this->active($userId)?->hasScope($scope) === true;
    }
}
