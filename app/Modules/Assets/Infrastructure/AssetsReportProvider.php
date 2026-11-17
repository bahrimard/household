<?php

declare(strict_types=1);

namespace App\Modules\Assets\Infrastructure;

use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Data\ReportLink;

final class AssetsReportProvider implements ReportProvider
{
    public function reports(): array
    {
        $m = 'Aset';

        return [
            new ReportLink('assets.register', 'Register aset', 'Daftar aset dengan biaya perolehan, akumulasi penyusutan, dan nilai buku.', 'assets.reports.register', 'assets.view', $m),
            new ReportLink('assets.schedule', 'Jadwal penyusutan', 'Jadwal dan status posting penyusutan seluruh aset.', 'assets.reports.schedule', 'assets.view', $m),
            new ReportLink('assets.by-category', 'Nilai aset per kategori', 'Biaya, akumulasi, dan nilai buku dikelompokkan per kategori.', 'assets.reports.by-category', 'assets.view', $m),
        ];
    }
}
