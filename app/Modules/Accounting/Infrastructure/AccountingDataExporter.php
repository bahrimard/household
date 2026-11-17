<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Infrastructure;

use App\Modules\Identity\Contracts\PersonalDataExporter;
use Illuminate\Support\Facades\DB;

/** Ekspor data pribadi pengguna (PRD §16.3): transaksi yang dibuatnya, impor, dan metadata lampiran. */
final class AccountingDataExporter implements PersonalDataExporter
{
    private const LIMIT = 5000;

    public function key(): string
    {
        return 'accounting';
    }

    public function export(string $userId): array
    {
        return [
            'transactions_created' => DB::table('transactions')->where('created_by', $userId)->orderBy('occurred_on')->limit(self::LIMIT)
                ->get(['id', 'household_id', 'type', 'status', 'occurred_on', 'description', 'amount', 'currency', 'reference_no', 'notes', 'created_at'])->all(),
            'import_batches' => DB::table('import_batches')->where('user_id', $userId)->orderBy('created_at')->limit(self::LIMIT)
                ->get(['id', 'household_id', 'filename', 'status', 'total_rows', 'committed_rows', 'created_at'])->all(),
            'attachments_uploaded' => DB::table('transaction_attachments')->where('uploaded_by', $userId)->limit(self::LIMIT)
                ->get(['id', 'transaction_id', 'original_name', 'mime_type', 'size_bytes', 'created_at'])->all(),
        ];
    }
}
