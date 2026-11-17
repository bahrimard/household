<?php

declare(strict_types=1);

namespace App\Modules\Assets\Infrastructure;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Assets\Application\AssetQueries;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Shared\Support\DashboardWidget;
use Carbon\CarbonImmutable;

/** Ringkasan aset di dasbor: jumlah aset aktif, total biaya, total nilai buku, dan tren 6 bulan. */
final class AssetsDashboardWidget implements DashboardWidget
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AssetQueries $queries,
        private readonly HouseholdDirectory $households,
    ) {}

    public function order(): int
    {
        return 40;
    }

    public function render(string $householdId, string $userId): ?string
    {
        if (! $this->authorizer->allows($userId, 'assets.view', ResourceContext::household($householdId))) {
            return null;
        }
        $household = $this->households->findHousehold($householdId);
        if ($household === null) {
            return null;
        }
        $today = CarbonImmutable::now($household->timezone)->format('Y-m-d');

        return view('assets::widgets.summary', [
            'summary' => $this->queries->summary($householdId, $userId, $today),
            'trend' => $this->queries->trend($householdId, $userId, 6, $today),
            'currency' => $household->baseCurrency,
        ])->render();
    }
}
