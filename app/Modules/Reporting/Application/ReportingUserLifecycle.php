<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Reporting\Infrastructure\Google\GoogleOAuth;
use App\Modules\Reporting\Models\IntegrationConnection;
use App\Modules\Reporting\Models\ReportDefinition;

/** Akun dianonimkan → token integrasi dicabut (upaya terbaik di Google) dan dihapus, laporan tersimpan dihapus. */
final class ReportingUserLifecycle
{
    public function __construct(private readonly GoogleOAuth $oauth, private readonly Auditor $auditor) {}

    public function onUserAnonymized(UserAnonymized $event): void
    {
        IntegrationConnection::query()->where('user_id', $event->userId)->get()->each(function (IntegrationConnection $connection) {
            if ($connection->revoked_at === null) {
                $this->oauth->revokeRemote($connection->refresh_token ?? $connection->access_token);
            }
            $connection->delete();
        });
        ReportDefinition::query()->where('user_id', $event->userId)->delete();

        $this->auditor->record('integration.data_erased', null, 'user', $event->userId, [], $event->userId);
    }
}
