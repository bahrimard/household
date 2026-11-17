<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Events\MemberRemoved;
use App\Modules\Location\Models\LocationPermission;
use App\Modules\Location\Models\LocationShare;
use Illuminate\Support\Facades\DB;

/**
 * Keanggotaan rumah tangga berakhir (keluar atau dikeluarkan): semua persetujuan lokasi di rumah tangga itu yang
 * melibatkan pengguna (sebagai pemilik lokasi maupun penerima) dicabut dan sesi berbagi dihentikan. Persetujuan bersifat
 * eksplisit dan terikat keanggotaan; bila orang itu bergabung lagi, persetujuan lama TIDAK boleh hidup kembali.
 */
final class LocationMembershipLifecycle
{
    public function __construct(private readonly SharingPolicies $policies, private readonly Auditor $auditor) {}

    public function onMemberRemoved(MemberRemoved $event): void
    {
        if ($event->userId === null) {
            return;
        }
        $userId = $event->userId;

        DB::transaction(function () use ($event, $userId) {
            LocationPermission::query()->where('household_id', $event->householdId)->whereNull('revoked_at')
                ->where(fn ($q) => $q->where('subject_user_id', $userId)->orWhere('viewer_user_id', $userId))
                ->get()->each(function (LocationPermission $permission) use ($event) {
                    $permission->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => null])->save();
                    if ($permission->sharing_policy_id !== null) {
                        $this->policies->revoke($permission->sharing_policy_id, null);
                    }
                    $this->auditor->record('location.consent_revoked', $event->householdId, 'location_permission', $permission->id, [
                        'subject_user_id' => $permission->subject_user_id, 'viewer_user_id' => $permission->viewer_user_id,
                        'scope' => $permission->scope, 'reason' => 'membership_ended',
                    ]);
                });

            LocationShare::query()->where('household_id', $event->householdId)->where('user_id', $userId)->where('status', 'active')
                ->get()->each(function (LocationShare $share) use ($event) {
                    $share->forceFill(['status' => 'stopped', 'stopped_at' => now()])->save();
                    $this->auditor->record('location.share_stopped', $event->householdId, 'location_share', $share->id, ['reason' => 'membership_ended']);
                });
        });
    }
}
