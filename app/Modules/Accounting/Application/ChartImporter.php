<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Models\Account;
use App\Shared\Domain\DomainRuleViolation;
use App\Shared\Support\Spreadsheet\TabularImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Impor bagan akun (format sama dengan ekspor). Akun yang kodenya sudah ada dilewati; induk harus ada (di berkas atau di COA). */
final class ChartImporter
{
    public function __construct(private readonly AccountService $accounts) {}

    /**
     * @return array{created: int, skipped: int, errors: list<string>}
     */
    public function import(string $householdId, string $userId, UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'csv'], true) || ! $file->isValid() || (int) $file->getSize() > ImportService::MAX_BYTES) {
            throw new DomainRuleViolation('Berkas harus XLSX atau CSV (maksimal 5 MB).', 'file');
        }
        try {
            $data = TabularImport::read((string) $file->getRealPath(), $ext, 2000);
        } catch (\Throwable) {
            throw new DomainRuleViolation('Berkas tidak dapat dibaca.', 'file');
        }

        $yes = fn (string $v): bool => in_array(mb_strtolower(trim($v)), ['ya', 'yes', 'true', '1', 'y'], true);
        $created = 0;
        $skipped = 0;
        $errors = [];
        $pending = array_values($data['rows']);

        DB::transaction(function () use (&$pending, &$created, &$skipped, &$errors, $householdId, $userId, $yes) {
            // Beberapa putaran agar induk yang muncul setelah anak tetap terselesaikan.
            for ($pass = 0; $pass < 6 && $pending !== []; $pass++) {
                $next = [];
                foreach ($pending as $i => $row) {
                    $code = trim((string) ($row['Kode'] ?? ''));
                    if (Account::query()->where('household_id', $householdId)->where('code', $code)->exists()) {
                        $skipped++;

                        continue;
                    }
                    $parentCode = trim((string) ($row['Kode Induk'] ?? ''));
                    $parent = $parentCode !== '' ? Account::query()->where('household_id', $householdId)->where('code', $parentCode)->first() : null;
                    if ($parentCode !== '' && $parent === null) {
                        $next[$i] = $row;

                        continue;
                    }
                    try {
                        $this->accounts->create($householdId, $userId, [
                            'code' => $code, 'name' => (string) ($row['Nama'] ?? ''), 'type' => mb_strtolower(trim((string) ($row['Tipe'] ?? ''))),
                            'parent_id' => $parent?->id, 'is_postable' => $yes((string) ($row['Dapat Diposting'] ?? 'ya')),
                            'is_cash' => $yes((string) ($row['Kas/Bank'] ?? '')), 'is_contra' => $yes((string) ($row['Kontra'] ?? '')),
                        ]);
                        $created++;
                    } catch (DomainRuleViolation $e) {
                        $errors[] = 'Baris '.($i + 2).' (kode '.$code.'): '.$e->getMessage();
                    }
                }
                $pending = $next;
            }
            foreach ($pending as $i => $row) {
                $errors[] = 'Baris '.($i + 2).': akun induk "'.($row['Kode Induk'] ?? '').'" tidak ditemukan.';
            }
        });

        return ['created' => $created, 'skipped' => $skipped, 'errors' => $errors];
    }
}
