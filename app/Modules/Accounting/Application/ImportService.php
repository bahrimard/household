<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Domain\ImportParsing;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\ImportBatch;
use App\Modules\Accounting\Models\ImportRow;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\DomainRuleViolation;
use App\Shared\Support\Spreadsheet\TabularImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Impor XLSX/CSV (PRD §6.7): unggah → pemetaan kolom → pratinjau (validasi, duplikat, galat) → commit menjadi
 * transaksi DRAF terhubung ke batch → riwayat → rollback batch yang belum diposting.
 */
final class ImportService
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** @var array<string, list<string>> kata kunci header untuk tebakan pemetaan otomatis */
    private const HINTS = [
        'date' => ['date', 'tanggal', 'tgl'],
        'description' => ['description', 'deskripsi', 'keterangan', 'uraian', 'memo'],
        'amount' => ['amount', 'jumlah', 'nominal', 'nilai'],
        'type' => ['type', 'tipe', 'jenis'],
        'account' => ['account', 'akun', 'rekening', 'bank'],
        'category' => ['category', 'kategori'],
        'reference' => ['reference', 'referensi', 'ref', 'no. referensi', 'nomor referensi'],
    ];

    public function __construct(
        private readonly TransactionService $transactions,
        private readonly Auditor $auditor,
    ) {}

    public function find(string $householdId, string $id): ?ImportBatch
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            return null;
        }

        return ImportBatch::query()->where('household_id', $householdId)->whereKey($id)->first();
    }

    /** @return list<ImportBatch> */
    public function history(string $householdId, int $limit = 50): array
    {
        return ImportBatch::query()->where('household_id', $householdId)->orderByDesc('created_at')->limit($limit)->get()->all();
    }

    public function upload(string $householdId, string $userId, UploadedFile $file): ImportBatch
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'csv'], true)) {
            throw new DomainRuleViolation('Berkas harus berformat XLSX atau CSV.', 'file');
        }
        if (! $file->isValid() || $file->getSize() === false || $file->getSize() <= 0 || $file->getSize() > self::MAX_BYTES) {
            throw new DomainRuleViolation('Berkas kosong atau lebih dari 5 MB.', 'file');
        }
        $path = (string) $file->getRealPath();
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $okMime = $ext === 'xlsx'
            ? in_array($mime, ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/octet-stream'], true)
            : str_starts_with($mime, 'text/') || $mime === 'application/csv' || $mime === 'application/x-empty';
        if (! $okMime) {
            throw new DomainRuleViolation('Isi berkas tidak sesuai dengan format '.strtoupper($ext).'.', 'file');
        }

        try {
            $data = TabularImport::read($path, $ext);
        } catch (\InvalidArgumentException $e) {
            throw new DomainRuleViolation($e->getMessage(), 'file');
        } catch (\Throwable) {
            throw new DomainRuleViolation('Berkas tidak dapat dibaca. Pastikan formatnya benar.', 'file');
        }
        if ($data['headers'] === [] || $data['rows'] === []) {
            throw new DomainRuleViolation('Berkas harus memiliki baris judul dan minimal satu baris data.', 'file');
        }

        return DB::transaction(function () use ($householdId, $userId, $file, $ext, $data) {
            $batch = ImportBatch::query()->create([
                'household_id' => $householdId, 'user_id' => $userId, 'filename' => $this->safeName($file->getClientOriginalName()),
                'format' => $ext, 'status' => 'uploaded', 'headers' => $data['headers'], 'mapping' => $this->guessMapping($data['headers']),
                'options' => [], 'total_rows' => count($data['rows']),
            ]);
            $now = now();
            foreach (array_chunk($data['rows'], 500, true) as $chunk) {
                $rows = [];
                foreach ($chunk as $i => $raw) {
                    $rows[] = [
                        'id' => (string) Str::uuid7(), 'import_batch_id' => $batch->id, 'row_no' => $i + 2, // baris 1 = judul
                        'raw' => json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                DB::table('import_rows')->insert($rows);
            }
            $this->auditor->record('finance.import.uploaded', $householdId, 'import_batch', $batch->id, ['rows' => $batch->total_rows, 'format' => $ext], $userId);

            return $batch;
        });
    }

    /**
     * Simpan pemetaan lalu hasilkan pratinjau.
     *
     * @param  array<string, ?string>  $mapping  kolom target → nama header
     * @param  array{default_account_id?: ?string}  $options
     */
    public function mapAndPreview(string $householdId, string $batchId, array $mapping, array $options): ImportBatch
    {
        $batch = $this->find($householdId, $batchId) ?? throw new DomainRuleViolation('Batch impor tidak ditemukan.');
        if (! in_array($batch->status, ['uploaded', 'previewed'], true)) {
            throw new DomainRuleViolation('Batch ini sudah di-commit atau di-rollback.');
        }

        $clean = [];
        foreach (array_keys(ImportParsing::FIELDS) as $field) {
            $header = $mapping[$field] ?? null;
            $clean[$field] = ($header !== null && $header !== '' && in_array($header, $batch->headers, true)) ? $header : null;
        }
        foreach (['date', 'amount'] as $required) {
            if ($clean[$required] === null) {
                throw new DomainRuleViolation('Kolom wajib belum dipetakan: '.ImportParsing::FIELDS[$required].'.', $required);
            }
        }
        $defaultAccount = $options['default_account_id'] ?? null;
        if ($defaultAccount === '' || $defaultAccount === null) {
            $defaultAccount = null;
            if ($clean['account'] === null) {
                throw new DomainRuleViolation('Pilih akun kas/bank bawaan atau petakan kolom akun.', 'default_account_id');
            }
        } elseif (! Account::query()->where('household_id', $householdId)->whereKey($defaultAccount)->where('is_postable', true)->where('is_active', true)->exists()) {
            throw new DomainRuleViolation('Akun bawaan tidak valid.', 'default_account_id');
        }

        return DB::transaction(function () use ($batch, $clean, $defaultAccount) {
            $batch->forceFill(['mapping' => $clean, 'options' => ['default_account_id' => $defaultAccount]])->save();
            $this->preview($batch);

            return $batch->refresh();
        });
    }

    private function preview(ImportBatch $batch): void
    {
        $accounts = Account::query()->where('household_id', $batch->household_id)->where('is_postable', true)->where('is_active', true)->get();
        /** @var array<string, Account> $byKey */
        $byKey = [];
        foreach ($accounts as $a) {
            $byKey[mb_strtolower($a->code)] = $a;
            $byKey[mb_strtolower($a->name)] ??= $a;
        }
        $fallback = ['income' => $byKey['4900'] ?? null, 'expense' => $byKey['5900'] ?? null];
        $map = $batch->mapping;
        $defaultAccountId = $batch->options['default_account_id'] ?? null;
        $seen = [];
        $counts = ['valid' => 0, 'duplicate' => 0, 'error' => 0];

        ImportRow::query()->where('import_batch_id', $batch->id)->orderBy('row_no')->each(function (ImportRow $row) use ($batch, $accounts, $byKey, $fallback, $map, $defaultAccountId, &$seen, &$counts) {
            $raw = $row->raw;
            $get = fn (string $field): string => ($map[$field] ?? null) !== null ? trim((string) ($raw[$map[$field]] ?? '')) : '';
            $errors = [];

            $date = ImportParsing::date($get('date'));
            if ($date === null) {
                $errors[] = 'Tanggal tidak valid ('.($get('date') ?: 'kosong').'); gunakan YYYY-MM-DD atau DD/MM/YYYY.';
            }
            $signed = ImportParsing::amount($get('amount'));
            if ($signed === null) {
                $errors[] = 'Jumlah tidak valid ('.($get('amount') ?: 'kosong').').';
            } elseif (bccomp($signed, '0', 4) === 0) {
                $errors[] = 'Jumlah tidak boleh nol.';
            }
            $description = $get('description');
            if ($description === '') {
                $errors[] = 'Deskripsi kosong.';
            } elseif (mb_strlen($description) > 500) {
                $errors[] = 'Deskripsi lebih dari 500 karakter.';
            }

            $type = null;
            if ($get('type') !== '') {
                $type = ImportParsing::type($get('type'));
                if ($type === null) {
                    $errors[] = 'Tipe tidak dikenali ('.$get('type').').';
                }
            } elseif ($signed !== null) {
                $type = str_starts_with($signed, '-') ? 'expense' : 'income';
            }

            $account = $get('account') !== '' ? ($byKey[mb_strtolower($get('account'))] ?? null) : ($defaultAccountId !== null ? $accounts->firstWhere('id', $defaultAccountId) : null);
            if ($account === null) {
                $errors[] = $get('account') !== '' ? 'Akun tidak ditemukan ('.$get('account').').' : 'Akun kas/bank tidak ditentukan.';
            }
            $category = $get('category') !== '' ? ($byKey[mb_strtolower($get('category'))] ?? null) : ($type !== null ? ($fallback[$type] ?? null) : null);
            if ($category === null && $type !== null) {
                $errors[] = $get('category') !== '' ? 'Kategori tidak ditemukan ('.$get('category').').' : 'Kategori tidak ditentukan.';
            }

            $parsed = null;
            $hash = null;
            if ($errors === [] && $date !== null && $signed !== null && $type !== null && $account !== null && $category !== null) {
                $amount = ltrim($signed, '-');
                $columns = match ($type) {
                    'income' => ['to_account_id' => $account->id, 'category_account_id' => $category->id],
                    'expense' => ['from_account_id' => $account->id, 'category_account_id' => $category->id],
                    default => ['from_account_id' => $account->id, 'to_account_id' => $category->id],
                };
                $parsed = ['type' => $type, 'occurred_on' => $date, 'description' => $description, 'amount' => $amount, 'reference_no' => $get('reference') ?: null] + $columns;
                try {
                    $this->transactions->validate($batch->household_id, $parsed);
                } catch (DomainRuleViolation $e) {
                    $errors[] = $e->getMessage();
                }
                $hashAmount = $type === 'expense' ? '-'.$amount : $amount;
                $hash = ImportParsing::hash($date, $hashAmount, $description, $account->id);
            }

            $status = 'valid';
            if ($errors !== []) {
                $status = 'error';
            } elseif ($hash !== null && (isset($seen[$hash]) || $this->existsAlready($batch->household_id, $hash, $parsed ?? []))) {
                $status = 'duplicate';
                $errors[] = isset($seen[$hash]) ? 'Duplikat dengan baris '.$seen[$hash].' pada berkas ini.' : 'Transaksi serupa sudah ada (tanggal, jumlah, deskripsi, dan akun sama).';
            }
            if ($hash !== null) {
                $seen[$hash] ??= $row->row_no;
            }
            $counts[$status]++;

            $row->forceFill(['parsed' => $parsed, 'status' => $status, 'errors' => $errors ?: null, 'hash' => $hash])->save();
        });

        $batch->forceFill([
            'status' => 'previewed', 'valid_rows' => $counts['valid'], 'duplicate_rows' => $counts['duplicate'], 'error_rows' => $counts['error'],
        ])->save();
    }

    /** @param  array<string, mixed>  $parsed */
    private function existsAlready(string $householdId, string $hash, array $parsed): bool
    {
        if (DB::table('transactions')->where('household_id', $householdId)->where('import_hash', $hash)->where('status', '<>', 'voided')->exists()) {
            return true;
        }
        if ($parsed === []) {
            return false;
        }
        $accountId = $parsed['type'] === 'income' ? $parsed['to_account_id'] : $parsed['from_account_id'];

        return DB::table('transactions')->where('household_id', $householdId)->where('status', '<>', 'voided')
            ->where('type', $parsed['type'])->where('occurred_on', $parsed['occurred_on'])->where('amount', $parsed['amount'])
            ->whereRaw('lower(description) = ?', [mb_strtolower((string) $parsed['description'])])
            ->where(fn ($q) => $q->where('from_account_id', $accountId)->orWhere('to_account_id', $accountId))->exists();
    }

    /** Buat transaksi DRAF dari baris valid (dan duplikat bila diminta). */
    public function commit(string $householdId, string $userId, string $batchId, bool $includeDuplicates = false): ImportBatch
    {
        return DB::transaction(function () use ($householdId, $userId, $batchId, $includeDuplicates) {
            $batch = ImportBatch::query()->where('household_id', $householdId)->whereKey($batchId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Batch impor tidak ditemukan.');
            if ($batch->status !== 'previewed') {
                throw new DomainRuleViolation($batch->status === 'uploaded' ? 'Lakukan pemetaan dan pratinjau terlebih dahulu.' : 'Batch ini sudah di-commit atau di-rollback.');
            }

            $statuses = $includeDuplicates ? ['valid', 'duplicate'] : ['valid'];
            $committed = 0;
            ImportRow::query()->where('import_batch_id', $batch->id)->whereIn('status', $statuses)->whereNotNull('parsed')->orderBy('row_no')
                ->each(function (ImportRow $row) use ($householdId, $userId, $batch, &$committed) {
                    [$transaction] = $this->transactions->create(
                        $householdId, $userId, (array) $row->parsed, 'import:'.$batch->id.':'.$row->row_no,
                        ['import_batch_id' => $batch->id, 'import_hash' => $row->hash],
                    );
                    $row->forceFill(['status' => 'imported', 'transaction_id' => $transaction->id])->save();
                    $committed++;
                });

            $batch->forceFill(['status' => 'committed', 'committed_rows' => $committed, 'committed_at' => now()])->save();
            $this->auditor->record('finance.import.committed', $householdId, 'import_batch', $batch->id, ['rows' => $committed], $userId);

            return $batch;
        });
    }

    /** Batalkan impor: hanya bila tidak ada transaksi batch yang sudah diposting. */
    public function rollback(string $householdId, string $userId, string $batchId): ImportBatch
    {
        return DB::transaction(function () use ($householdId, $userId, $batchId) {
            $batch = ImportBatch::query()->where('household_id', $householdId)->whereKey($batchId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Batch impor tidak ditemukan.');
            if ($batch->status !== 'committed') {
                throw new DomainRuleViolation('Hanya batch yang sudah di-commit yang dapat di-rollback.');
            }
            $locked = DB::table('transactions')->where('import_batch_id', $batch->id)->whereIn('status', ['posted', 'voided'])->count();
            if ($locked > 0) {
                throw new DomainRuleViolation("Rollback ditolak: {$locked} transaksi dari batch ini sudah diposting. Gunakan void untuk membatalkannya satu per satu.");
            }

            foreach (DB::table('transaction_attachments')->whereIn('transaction_id', DB::table('transactions')->where('import_batch_id', $batch->id)->select('id'))->get(['disk', 'path']) as $a) {
                Storage::disk((string) $a->disk)->delete((string) $a->path);
            }
            DB::table('import_rows')->where('import_batch_id', $batch->id)->where('status', 'imported')->update(['status' => 'valid', 'transaction_id' => null]);
            $deleted = DB::table('transactions')->where('import_batch_id', $batch->id)->delete();
            $batch->forceFill(['status' => 'rolled_back', 'rolled_back_at' => now()])->save();
            $this->auditor->record('finance.import.rolled_back', $householdId, 'import_batch', $batch->id, ['deleted' => $deleted], $userId);

            return $batch;
        });
    }

    /** Batalkan batch yang belum di-commit (hapus baris mentah). */
    public function discard(string $householdId, string $userId, string $batchId): void
    {
        $batch = $this->find($householdId, $batchId) ?? throw new DomainRuleViolation('Batch impor tidak ditemukan.');
        if (! in_array($batch->status, ['uploaded', 'previewed'], true)) {
            throw new DomainRuleViolation('Hanya batch yang belum di-commit yang dapat dibuang.');
        }
        $batch->delete();
        $this->auditor->record('finance.import.discarded', $householdId, 'import_batch', $batchId, [], $userId);
    }

    /** @return list<array{row_no: int, status: string, errors: string, raw: string}> */
    public function errorReport(ImportBatch $batch): array
    {
        return ImportRow::query()->where('import_batch_id', $batch->id)->whereIn('status', ['error', 'duplicate'])->orderBy('row_no')->get()
            ->map(fn (ImportRow $r) => [
                'row_no' => $r->row_no, 'status' => $r->status, 'errors' => implode('; ', $r->errors ?? []),
                'raw' => implode(' | ', array_map(fn ($v) => (string) $v, $r->raw)),
            ])->all();
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, ?string>
     */
    private function guessMapping(array $headers): array
    {
        $mapping = [];
        foreach (self::HINTS as $field => $words) {
            $mapping[$field] = null;
            foreach ($headers as $header) {
                if (in_array(mb_strtolower(trim($header)), $words, true)) {
                    $mapping[$field] = $header;
                    break;
                }
            }
        }

        return $mapping;
    }

    private function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));

        return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?: 'impor', 0, 255);
    }
}
