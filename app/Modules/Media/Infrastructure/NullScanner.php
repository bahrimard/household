<?php

declare(strict_types=1);

namespace App\Modules\Media\Infrastructure;

use App\Modules\Media\Contracts\MalwareScanner;
use App\Modules\Media\Data\ScanResult;

/** Pemindai bawaan: tidak memindai (semua dianggap bersih). Ganti dengan ClamAV lewat MEDIA_SCANNER=clamav. */
final class NullScanner implements MalwareScanner
{
    public function scan(string $path): ScanResult
    {
        return ScanResult::clean();
    }
}
