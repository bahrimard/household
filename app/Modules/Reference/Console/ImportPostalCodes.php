<?php

declare(strict_types=1);

namespace App\Modules\Reference\Console;

use App\Modules\Reference\Application\PostalCodeImporter;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Console\Command;

final class ImportPostalCodes extends Command
{
    protected $signature = 'reference:import-postal-codes
        {--file= : CSV "kode,kodepos" (boleh .gz): kode kelurahan/desa Kemendagri dan kode pos 5 digit. WAJIB; aplikasi belum membawa data kode pos}
        {--source=csv-lokal : Label sumber yang disimpan pada tiap baris (maks 60 karakter)}
        {--force : Terima berkas yang menyusut lebih dari 10 persen}
        {--strict : Gagal bila ada kode wilayah yang tidak dikenal (bawaan: dilewati dan dilaporkan)}';

    protected $description = 'Impor kode pos per kelurahan/desa dari CSV lokal. Idempotent; pasangan yang hilang dari berkas dihapus';

    public function handle(PostalCodeImporter $importer): int
    {
        $file = $this->option('file');
        if (! is_string($file) || $file === '') {
            $this->error('Opsi --file wajib: berikan CSV "kode,kodepos" (format di PostalCodeImporter).');

            return self::FAILURE;
        }

        $source = (string) $this->option('source');
        if ($source === '' || mb_strlen($source) > 60) {
            $this->error('--source kosong atau lebih dari 60 karakter.');

            return self::FAILURE;
        }

        try {
            $r = $importer->import($file, $source, force: (bool) $this->option('force'), strict: (bool) $this->option('strict'));
        } catch (DomainRuleViolation $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Kode pos diimpor: %d pasangan untuk %d kelurahan/desa; baris tanpa kode pos dilewati: %d; kode wilayah tak dikenal dilewati: %d; dihapus: %d.',
            $r['rows'], $r['villages'], $r['skipped_empty'], $r['unknown'], $r['removed'],
        ));

        return self::SUCCESS;
    }
}
