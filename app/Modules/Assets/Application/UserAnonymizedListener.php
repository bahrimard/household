<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Identity\Events\UserAnonymized;
use Illuminate\Support\Facades\DB;

/**
 * Akun dianonimkan: catatan bebas buatan pengguna dibersihkan. Aset dan jurnal rumah tangga TIDAK dihapus (catatan
 * keuangan bersifat immutable); aset privat milik pengguna dibersihkan dari teks bebas pengenalnya.
 */
final class UserAnonymizedListener
{
    public function handle(UserAnonymized $event): void
    {
        $now = now();
        DB::table('assets')->where('created_by', $event->userId)->where('classification', 'private')
            ->update(['description' => null, 'serial_number' => null, 'location' => null, 'notes' => null, 'updated_at' => $now]);
        DB::table('assets')->where('created_by', $event->userId)->update(['notes' => null, 'updated_at' => $now]);
        DB::table('asset_valuations')->where('created_by', $event->userId)->update(['notes' => null, 'source' => null, 'updated_at' => $now]);
        DB::table('asset_maintenance_records')->where('created_by', $event->userId)->update(['vendor' => null, 'updated_at' => $now]);
        DB::table('asset_disposals')->where('created_by', $event->userId)->update(['notes' => null, 'counterparty' => null, 'updated_at' => $now]);
    }
}
