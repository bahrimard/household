<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Data\ReportLink;

final class StaticReportProvider implements ReportProvider
{
    /** @var list<ReportLink> */
    public static array $links = [];

    public function reports(): array
    {
        return self::$links;
    }
}
