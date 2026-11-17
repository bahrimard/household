<?php

declare(strict_types=1);

namespace Tests\Feature\Media\Fakes;

use App\Modules\Media\Contracts\MalwareScanner;
use App\Modules\Media\Data\ScanResult;
use RuntimeException;

/** Pemindai uji: menyatakan terinfeksi bila isi berkas memuat "EICAR"; dapat dibuat tidak tersedia. */
final class FlagEicarScanner implements MalwareScanner
{
    public bool $down = false;

    public int $scans = 0;

    public function scan(string $path): ScanResult
    {
        $this->scans++;
        if ($this->down) {
            throw new RuntimeException('clamd tidak terjangkau');
        }

        return str_contains((string) file_get_contents($path), 'EICAR') ? ScanResult::infected('Eicar-Test-Signature') : ScanResult::clean();
    }
}
