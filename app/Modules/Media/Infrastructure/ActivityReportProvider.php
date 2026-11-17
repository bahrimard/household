<?php

declare(strict_types=1);

namespace App\Modules\Media\Infrastructure;

use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Data\ReportLink;

final class ActivityReportProvider implements ReportProvider
{
    public function reports(): array
    {
        return [
            new ReportLink(
                'activity-report', 'Laporan aktivitas',
                'Ringkasan akhir tiap aktivitas: peserta, pengeluaran, media, dan tempat (HTML dan PDF).',
                'activities.index', 'activities.view', 'Aktivitas',
            ),
        ];
    }
}
