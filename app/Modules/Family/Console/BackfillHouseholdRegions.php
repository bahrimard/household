<?php

declare(strict_types=1);

namespace App\Modules\Family\Console;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Models\Household;
use App\Modules\Reference\Contracts\RegionDirectory;
use App\Modules\Reference\Data\RegionView;
use Illuminate\Console\Command;

/**
 * Mengisi kode wilayah rumah tangga lama dari teks bebas `state` (provinsi) dan `regional` (kota/kabupaten).
 * Hanya mengisi bila cocok TEPAT dan tunggal; ambigu atau tak dikenal dilewati dan dilaporkan.
 * Tidak pernah mengubah atau menghapus teks lama. Idempotent: hanya rumah tangga yang `province_code`-nya masih kosong.
 */
final class BackfillHouseholdRegions extends Command
{
    protected $signature = 'family:backfill-household-regions {--dry-run : Hanya laporkan, jangan menyimpan}';

    protected $description = 'Isi kode provinsi/kabupaten-kota rumah tangga lama dari teks alamat bebas bila cocok tunggal dengan data wilayah resmi';

    public function handle(RegionDirectory $regions, Auditor $auditor): int
    {
        $dry = (bool) $this->option('dry-run');
        $stats = ['filled_province' => 0, 'filled_regency' => 0, 'skipped' => 0];

        Household::query()->where('country_code', 'ID')->whereNull('province_code')->whereNotNull('state')
            ->orderBy('id')->each(function (Household $h) use ($regions, $auditor, $dry, &$stats) {
                $province = $this->unique($regions->findByName($this->province((string) $h->state), 1));
                if ($province === null) {
                    $stats['skipped']++;
                    $this->line("lewati {$h->id}: provinsi tidak cocok tunggal");

                    return;
                }

                $regency = null;
                if ($h->regional !== null && trim((string) $h->regional) !== '') {
                    $regency = $this->unique($this->regency($regions, (string) $h->regional, $province));
                }

                $stats['filled_province']++;
                if ($regency !== null) {
                    $stats['filled_regency']++;
                }

                if ($dry) {
                    return;
                }
                $h->forceFill(['province_code' => $province->code, 'regency_code' => $regency?->code])->save();
                $auditor->record('household.region_backfilled', $h->id, 'household', $h->id, ['province' => $province->code, 'regency' => $regency?->code]);
            });

        $this->info(sprintf(
            '%sProvinsi terisi: %d; kabupaten/kota terisi: %d; dilewati: %d.',
            $dry ? '[dry-run] ' : '', $stats['filled_province'], $stats['filled_regency'], $stats['skipped'],
        ));

        return self::SUCCESS;
    }

    private function province(string $text): string
    {
        $t = trim(preg_replace('/^(provinsi|prov\.?)\s+/i', '', trim($text)) ?? $text);

        return match (mb_strtolower($t)) {
            'dki jakarta', 'jakarta', 'dki' => 'Daerah Khusus Ibukota Jakarta',
            'di yogyakarta', 'diy', 'yogyakarta', 'jogja' => 'Daerah Istimewa Yogyakarta',
            default => $t,
        };
    }

    /** @return list<RegionView> */
    private function regency(RegionDirectory $regions, string $text, RegionView $province): array
    {
        $t = trim((string) preg_replace('/^(kab\.?|kabupaten)\s+/i', 'Kabupaten ', trim($text)));
        $t = (string) preg_replace('/^kota\s+/i', 'Kota ', $t);
        $candidates = preg_match('/^(Kabupaten|Kota) /', $t) === 1 ? [$t] : ['Kota '.$t, 'Kabupaten '.$t, $t];

        $found = [];
        foreach ($candidates as $name) {
            foreach ($regions->findByName($name, 2, $province->code) as $r) {
                $found[$r->code] = $r;
            }
        }

        return array_values($found);
    }

    /** @param  list<RegionView>  $matches */
    private function unique(array $matches): ?RegionView
    {
        return count($matches) === 1 ? $matches[0] : null;
    }
}
