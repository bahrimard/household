<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Infrastructure;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Accounting\Application\ReportService;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Shared\Support\DashboardWidget;
use Carbon\CarbonImmutable;

/** Ringkasan keuangan bulan berjalan di dasbor utama. */
final class FinanceDashboardWidget implements DashboardWidget
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly ReportService $reports,
        private readonly HouseholdDirectory $households,
    ) {}

    public function order(): int
    {
        return 30;
    }

    public function render(string $householdId, string $userId): ?string
    {
        if (! $this->authorizer->allows($userId, 'finance.view', ResourceContext::household($householdId))) {
            return null;
        }
        $household = $this->households->findHousehold($householdId);
        if ($household === null) {
            return null;
        }
        $today = CarbonImmutable::now($household->timezone);
        $summary = $this->reports->dashboard($householdId, $today->startOfMonth()->format('Y-m-d'), $today->endOfMonth()->format('Y-m-d'), 1);

        return view('accounting::widgets.summary', ['summary' => $summary, 'currency' => $household->baseCurrency])->render();
    }
}
