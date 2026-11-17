<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Data;

/**
 * Perintah memposting jurnal berimbang oleh modul lain (mis. Assets: akuisisi, penyusutan, pelepasan).
 * Poster membungkusnya dalam sebuah transaksi berstatus "posted" sehingga muncul di riwayat transaksi.
 */
final readonly class PostJournal
{
    /**
     * @param  list<JournalLineData>  $lines
     * @param  string  $transactionType  salah satu tipe transaksi (mis. asset_acquisition, asset_disposal, adjustment)
     */
    public function __construct(
        public string $householdId,
        public string $entryDate,          // Y-m-d
        public string $description,
        public string $transactionType,
        public array $lines,
        public string $userId,
        public ?string $idempotencyKey = null,
        public ?string $reference = null,
        public ?string $sourceType = null, // mis. 'asset'
        public ?string $sourceId = null,
        public ?string $activityId = null,
        public ?string $counterpartyId = null,
    ) {}
}
