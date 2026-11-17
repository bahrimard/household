<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Family\Models\HouseholdInvitation;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Memberi tahu pemilik rumah tangga bahwa ada undangan yang sudah diterima dan menunggu persetujuan.
 * Notifikasi pelengkap: bila gagal, alur undangan tidak boleh ikut gagal. Isi hanya nama penerima dan rumah tangga
 * (tanpa email dan tanpa token).
 */
final class ApprovalNotifier
{
    public function awaitingApproval(HouseholdInvitation $invitation, string $acceptedByUserId): void
    {
        if (! app()->bound(Notifier::class)) {
            return;
        }

        try {
            $household = (string) DB::table('households')->where('id', $invitation->household_id)->value('name');
            $name = (string) DB::table('person_user_links as pul')->join('persons as p', 'p.id', '=', 'pul.person_id')
                ->where('pul.user_id', $acceptedByUserId)->value('p.full_name');

            // Pemilik aktif, kecuali pengundang sendiri (ia sudah tahu).
            $owners = DB::table('household_members as hm')
                ->join('roles as r', 'r.id', '=', 'hm.role_id')
                ->join('person_user_links as pul', 'pul.person_id', '=', 'hm.person_id')
                ->where('hm.household_id', $invitation->household_id)->where('hm.status', 'active')->where('r.key', 'owner')
                ->where('pul.user_id', '<>', $invitation->invited_by_user_id)
                ->pluck('pul.user_id')->unique()->all();

            foreach ($owners as $ownerUserId) {
                app(Notifier::class)->notify(
                    (string) $ownerUserId,
                    'family.invitation_awaiting_approval',
                    'Undangan menunggu persetujuan Anda',
                    ($name !== '' ? $name : 'Seseorang').' menerima undangan ke '.$household.' dan menunggu persetujuan Anda.',
                    ['invitation_id' => $invitation->id],
                    $invitation->household_id,
                    '/household',
                );
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
