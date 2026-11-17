<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Contracts;

use App\Modules\Reporting\Data\ReportLink;

/** Modul mendaftarkan laporannya (tag "report-provider") agar muncul di halaman pusat Laporan. */
interface ReportProvider
{
    public const TAG = 'report-provider';

    /** @return list<ReportLink> */
    public function reports(): array;
}
