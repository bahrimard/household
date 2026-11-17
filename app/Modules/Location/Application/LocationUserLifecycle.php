<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Location\Models\EmergencyIncident;
use App\Modules\Location\Models\LocationPermission;
use App\Modules\Location\Models\LocationRecord;
use App\Modules\Location\Models\LocationSetting;
use App\Modules\Location\Models\LocationShare;
use Illuminate\Support\Facades\DB;

/** Akun dianonimkan → seluruh data lokasi pengguna dihapus, izin dicabut (juga di kebijakan berbagi Access). */
final class LocationUserLifecycle
{
    public function __construct(private readonly SharingPolicies $policies, private readonly Auditor $auditor) {}

    public function onUserAnonymized(UserAnonymized $event): void
    {
        DB::transaction(function () use ($event) {
            $userId = $event->userId;

            LocationPermission::query()->whereNull('revoked_at')->whereNotNull('sharing_policy_id')
                ->where(fn ($q) => $q->where('subject_user_id', $userId)->orWhere('viewer_user_id', $userId))
                ->get()->each(fn (LocationPermission $p) => $this->policies->revoke((string) $p->sharing_policy_id, $userId));

            LocationPermission::query()->where(fn ($q) => $q->where('subject_user_id', $userId)->orWhere('viewer_user_id', $userId))->delete();
            LocationRecord::query()->where('user_id', $userId)->delete();
            LocationShare::query()->where('user_id', $userId)->delete();
            EmergencyIncident::query()->where('user_id', $userId)->delete();
            LocationSetting::query()->where('user_id', $userId)->delete();

            $this->auditor->record('location.data_erased', null, 'user', $userId, [], $userId);
        });
    }
}
