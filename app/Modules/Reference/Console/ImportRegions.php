<?php

declare(strict_types=1);

namespace App\Modules\Reference\Console;

use App\Modules\Reference\Application\ReferenceDataLoader;
use App\Modules\Reference\Application\RegionImporter;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Console\Command;

final class ImportRegions extends Command
{
    protected $signature = 'reference:import-regions
        {--file= : CSV "kode,nama" (boleh .gz); bawaan: snapshot Kepmendagri 2025 yang ikut modul}
        {--force : Terima snapshot yang menyusut lebih dari 10 persen}
        {--if-changed : Lewati bila berkas sama persis dengan snapshot yang terakhir dimuat (dipakai skrip deploy)}';

    protected $description = 'Impor snapshot wilayah administrasi (provinsi sampai kelurahan/desa). Idempotent; satuan yang hilang dinonaktifkan, tidak dihapus';

    public function handle(RegionImporter $importer): int
    {
        $custom = $this->option('file');
        $path = is_string($custom) && $custom !== '' ? $custom : RegionImporter::bundledPath();

        if ($this->option('if-changed') && $importer->isCurrent($path)) {
            $this->info('Snapshot wilayah tidak berubah; impor dilewati.');

            return self::SUCCESS;
        }

        try {
            $result = $importer->import($path, force: (bool) $this->option('force'));
        } catch (DomainRuleViolation $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($custom === null || $custom === '') {
            $expected = $this->expectedLevels();
            if ($expected !== null && $expected !== $result['levels']) {
                $this->error('Jumlah per tingkat tidak sama dengan yang tercatat pada source-hashes.json: '.json_encode($result['levels']));

                return self::FAILURE;
            }
        }

        $l = $result['levels'];
        $this->info(sprintf(
            'Wilayah diimpor: %d satuan (provinsi %d, kab/kota %d, kecamatan %d, kelurahan/desa %d); dinonaktifkan: %d.',
            $result['total'], $l[1], $l[2], $l[3], $l[4], $result['deactivated'],
        ));

        return self::SUCCESS;
    }

    /** @return array<int, int>|null */
    private function expectedLevels(): ?array
    {
        $file = ReferenceDataLoader::dataPath('source-hashes.json');
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        $levels = $data['regions']['levels'] ?? null;

        return is_array($levels) ? array_map('intval', array_combine(array_map('intval', array_keys($levels)), $levels)) : null;
    }
}
