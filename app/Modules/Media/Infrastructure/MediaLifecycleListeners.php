<?php

declare(strict_types=1);

namespace App\Modules\Media\Infrastructure;

use App\Modules\Identity\Events\UserAnonymized;
use Illuminate\Support\Facades\DB;

/**
 * Anonimisasi akun: bersihkan data pribadi pada metadata media yang diunggah pengguna (GPS/EXIF, keterangan, nama berkas asli)
 * dan batalkan pekerjaan unggah yang tertunda. Memakai uploaded_by_user_id (bukan tautan person, karena modul Family
 * dapat sudah melepas tautan itu saat listener ini berjalan). Berkas arsip rumah tangga tetap ada (dimiliki bersama).
 */
final class MediaLifecycleListeners
{
    public function onUserAnonymized(UserAnonymized $event): void
    {
        DB::transaction(function () use ($event) {
            $ids = DB::table('media_assets')->where('uploaded_by_user_id', $event->userId)->pluck('id');

            DB::table('media_metadata')->whereIn('media_asset_id', $ids)->update(['exif' => null, 'gps_lat' => null, 'gps_lng' => null, 'updated_at' => now()]);
            foreach (DB::table('media_assets')->whereIn('id', $ids)->get(['id', 'original_name']) as $row) {
                $ext = strtolower(pathinfo((string) $row->original_name, PATHINFO_EXTENSION));
                DB::table('media_assets')->where('id', $row->id)->update([
                    'original_name' => 'berkas-'.substr((string) $row->id, 0, 8).($ext !== '' ? '.'.$ext : ''),
                    'caption' => null, 'updated_at' => now(),
                ]);
            }

            DB::table('upload_jobs')->where('user_id', $event->userId)->whereIn('status', ['queued', 'processing'])
                ->update(['status' => 'failed', 'last_error' => 'Akun dihapus', 'finished_at' => now(), 'updated_at' => now()]);
            DB::table('upload_jobs')->where('user_id', $event->userId)->update(['params' => null]);
        });
    }
}
