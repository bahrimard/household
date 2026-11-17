<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Data;

final readonly class ReportLink
{
    public function __construct(
        public string $key,
        public string $title,
        public string $description,
        public string $routeName,     // rute berparameter-kosong yang menampilkan laporan
        public string $permission,    // izin yang dibutuhkan untuk melihatnya (mis. 'finance.view')
        public string $module,        // label kelompok, mis. 'Keuangan'
    ) {}
}
