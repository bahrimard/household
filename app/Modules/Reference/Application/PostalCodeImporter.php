<?php

declare(strict_types=1);

namespace App\Modules\Reference\Application;

use App\Modules\Reference\Domain\RegionCode;
use App\Modules\Reference\Infrastructure\ReferenceCache;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mengimpor kode pos per kelurahan/desa dari CSV lokal (boleh .gz). Format (UTF-8, koma):
 *
 *     kode,kodepos
 *     32.73.01.1002,40152
 *
 * - `kode`: kode wilayah Kemendagri tingkat kelurahan/desa (xx.xx.xx.xxxx) yang ada di ref_regions.
 * - `kodepos`: 5 digit; boleh kosong (baris dilewati). Satu `kode` boleh muncul di beberapa baris (beberapa kode pos).
 * - Baris pertama yang diawali "kode" dianggap header. Cocok dengan keluaran cahyadsn/wilayah_kodepos (kode,kodepos).
 *
 * Idempotent: upsert menurut (kode, kodepos); pasangan yang hilang dari berkas dihapus (alamat menyimpan teks, bukan FK).
 * Seluruh berkas divalidasi sebelum database disentuh. Kode wilayah yang tidak dikenal dilewati dan dihitung
 * (edisi kode pos dan kode wilayah bisa berbeda), kecuali `$strict`. Berkas yang menyusutkan jumlah pasangan
 * lebih dari 10% ditolak tanpa `$force`.
 */
final class PostalCodeImporter
{
    public function __construct(private readonly ReferenceCache $cache) {}

    /**
     * @return array{rows: int, villages: int, skipped_empty: int, unknown: int, removed: int}
     */
    public function import(string $path, string $source, bool $force = false, bool $strict = false): array
    {
        $parsed = $this->read($path);
        $pairs = $parsed['pairs'];

        $known = [];
        foreach (array_chunk(array_values(array_unique(array_column($pairs, 0))), 5000) as $codes) {
            foreach (DB::table('ref_regions')->where('level', 4)->whereIn('code', $codes)->pluck('code') as $code) {
                $known[(string) $code] = true;
            }
        }

        $unknownCodes = [];
        $accepted = [];
        foreach ($pairs as [$code, $postal]) {
            if (! isset($known[$code])) {
                $unknownCodes[$code] = true;

                continue;
            }
            $accepted[] = [$code, $postal];
        }
        if ($strict && $unknownCodes !== []) {
            throw new DomainRuleViolation('Kode wilayah tidak dikenal pada berkas kode pos: '.implode(', ', array_slice(array_keys($unknownCodes), 0, 5)));
        }
        if ($accepted === []) {
            throw new DomainRuleViolation('Tidak ada baris kode pos yang cocok dengan wilayah di database.');
        }

        $existing = DB::table('ref_postal_codes')->count();
        if (! $force && $existing > 0 && count($accepted) < (int) floor($existing * 0.9)) {
            throw new DomainRuleViolation(sprintf('Berkas menyusut dari %d ke %d pasangan; gunakan --force bila memang disengaja.', $existing, count($accepted)));
        }

        $now = Carbon::now();
        $removed = 0;

        DB::transaction(function () use ($accepted, $source, $now, &$removed) {
            foreach (array_chunk($accepted, 1000) as $chunk) {
                $batch = array_map(fn (array $p) => [
                    'id' => (string) Str::uuid7(),
                    'village_code' => $p[0],
                    'postal_code' => $p[1],
                    'source' => $source,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk);
                DB::table('ref_postal_codes')->upsert($batch, ['village_code', 'postal_code'], ['source', 'updated_at']);
            }

            $keep = [];
            foreach ($accepted as [$code, $postal]) {
                $keep[$code.'|'.$postal] = true;
            }
            $stale = [];
            foreach (DB::table('ref_postal_codes')->get(['id', 'village_code', 'postal_code']) as $row) {
                if (! isset($keep[$row->village_code.'|'.$row->postal_code])) {
                    $stale[] = $row->id;
                }
            }
            foreach (array_chunk($stale, 1000) as $ids) {
                $removed += DB::table('ref_postal_codes')->whereIn('id', $ids)->delete();
            }
        });

        $this->cache->bump();

        return [
            'rows' => count($accepted),
            'villages' => count(array_unique(array_column($accepted, 0))),
            'skipped_empty' => $parsed['skipped_empty'],
            'unknown' => count($unknownCodes),
            'removed' => $removed,
        ];
    }

    /**
     * @return array{pairs: list<array{0: string, 1: string}>, skipped_empty: int}
     */
    public function read(string $path): array
    {
        $gz = str_ends_with($path, '.gz');
        $handle = $gz ? @gzopen($path, 'rb') : @fopen($path, 'rb');
        if ($handle === false) {
            throw new DomainRuleViolation('Berkas kode pos tidak dapat dibaca: '.$path);
        }

        $seen = [];
        $pairs = [];
        $empty = 0;
        $first = true;
        try {
            while (($line = $gz ? gzgets($handle) : fgets($handle)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                if ($first) {
                    $first = false;
                    if (str_starts_with($line, "\xEF\xBB\xBF")) {
                        $line = substr($line, 3);
                    }
                    if (stripos($line, 'kode') === 0) {
                        continue; // header
                    }
                }
                $cols = str_getcsv($line, ',', '"', '');
                if (count($cols) !== 2) {
                    throw new DomainRuleViolation('Baris kode pos tidak valid: '.$line);
                }
                [$code, $postal] = [trim($cols[0]), trim($cols[1])];
                if (! RegionCode::isValid($code) || RegionCode::of($code)->level() !== 4) {
                    throw new DomainRuleViolation('Kode kelurahan/desa tidak valid pada berkas kode pos: '.$code);
                }
                if ($postal === '') {
                    $empty++;

                    continue;
                }
                if (preg_match('/^\d{5}$/', $postal) !== 1) {
                    throw new DomainRuleViolation(sprintf('Kode pos harus 5 digit (kode %s): %s', $code, $postal));
                }
                if (! isset($seen[$code.'|'.$postal])) {
                    $seen[$code.'|'.$postal] = true;
                    $pairs[] = [$code, $postal];
                }
            }
        } finally {
            $gz ? gzclose($handle) : fclose($handle);
        }

        return ['pairs' => $pairs, 'skipped_empty' => $empty];
    }
}
