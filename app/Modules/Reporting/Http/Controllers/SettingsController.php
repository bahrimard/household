<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\CurrentHousehold;
use Illuminate\View\View;

/** Hub Pengaturan: tautan ke pengaturan akun, rumah tangga, integrasi, dan laporan tersimpan. */
final class SettingsController
{
    use AuthorizesResources;

    public function __construct(private readonly CurrentHousehold $current) {}

    public function index(): View
    {
        $householdId = $this->current->id();
        $context = $householdId === null ? null : ResourceContext::household($householdId);

        return view('reporting::settings.index', [
            'hasHousehold' => $householdId !== null,
            'canIntegrations' => $this->can('integrations.manage', $context),
            'canReports' => $householdId !== null && $this->can('reports.view', $context),
        ]);
    }
}
