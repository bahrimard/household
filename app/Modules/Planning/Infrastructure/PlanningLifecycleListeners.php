<?php

declare(strict_types=1);

namespace App\Modules\Planning\Infrastructure;

use App\Modules\Identity\Events\UserAnonymized;
use Illuminate\Support\Facades\DB;

/** Anonimisasi akun: hapus data pribadi Planning; acara bersama tetap ada tanpa pembuat. */
final class PlanningLifecycleListeners
{
    public function onUserAnonymized(UserAnonymized $event): void
    {
        DB::transaction(function () use ($event) {
            $userId = $event->userId;
            DB::table('calendars')->where('owner_user_id', $userId)->delete();           // acara di dalamnya ikut terhapus (cascade)
            DB::table('events')->where('created_by_user_id', $userId)->update(['created_by_user_id' => null]);
            DB::table('reminders')->where('user_id', $userId)->delete();
            DB::table('notifications')->where('user_id', $userId)->delete();
            DB::table('planning_user_settings')->where('user_id', $userId)->delete();
        });
    }
}
