<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Reporting\Contracts\ReportProvider;
use RuntimeException;

final class ExplodingReportProvider implements ReportProvider
{
    public function reports(): array
    {
        throw new RuntimeException('laporan rusak');
    }
}
