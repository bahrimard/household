<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Contracts;

use App\Modules\Reporting\Data\LiveBroadcast;

/** Port siaran langsung (YouTube Live). */
interface LiveStreamGateway
{
    /** @param  'private'|'unlisted'|'public'  $privacy */
    public function createBroadcast(string $userId, string $title, string $privacy = 'private'): LiveBroadcast;

    public function endBroadcast(string $userId, string $externalId): void;
}
