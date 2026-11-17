<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Identity\Events\UserAnonymized;
use Illuminate\Support\Facades\DB;

/**
 * Akun dianonimkan: catatan bebas pada draf dan nama berkas dibersihkan. Transaksi posted dan jurnal TIDAK diubah
 * (catatan keuangan rumah tangga bersifat immutable; created_by hanya berupa ID opak setelah akun dianonimkan).
 */
final class UserAnonymizedListener
{
    public function handle(UserAnonymized $event): void
    {
        DB::table('transactions')->where('created_by', $event->userId)->whereIn('status', ['draft', 'pending'])
            ->update(['notes' => null, 'updated_at' => now()]);
        DB::table('transaction_attachments')->where('uploaded_by', $event->userId)->update(['original_name' => 'lampiran', 'updated_at' => now()]);
        DB::table('import_batches')->where('user_id', $event->userId)->update(['filename' => 'impor-anonim', 'updated_at' => now()]);
    }
}
