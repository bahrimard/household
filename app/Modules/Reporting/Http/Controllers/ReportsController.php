<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Reporting\Application\ReportCatalog;
use App\Modules\Reporting\Application\SavedReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class ReportsController
{
    use AuthorizesResources;

    public function __construct(private readonly CurrentHousehold $current) {}

    public function index(Request $request, ReportCatalog $catalog, SavedReportService $saved): View
    {
        $userId = (string) $request->user()->getAuthIdentifier();
        $householdId = $this->current->requireId();
        $this->authorizeFor('reports.view', ResourceContext::household($householdId));

        $groups = $catalog->visibleFor($userId, $householdId);
        $options = [];
        foreach ($groups as $module => $links) {
            foreach ($links as $link) {
                $options[$link->key] = $module.': '.$link->title;
            }
        }

        return view('reporting::reports.index', [
            'groups' => $groups,
            'saved' => $saved->listFor($userId, $householdId),
            'reportOptions' => $options,
            'userId' => $userId,
        ]);
    }

    public function store(Request $request, SavedReportService $saved): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('reports.view', ResourceContext::household($householdId));

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'report_key' => ['required', 'string', 'max:100'],
            'parameters' => ['nullable', 'string', 'max:4000'],
            'visibility' => ['required', 'in:personal,household'],
        ]);

        $saved->create(
            (string) $request->user()->getAuthIdentifier(), $householdId, $data['name'], $data['report_key'],
            SavedReportService::parseParameters($data['parameters'] ?? null), $data['visibility'],
        );

        return redirect()->route('reports.index')->with('status', 'Laporan disimpan.');
    }

    public function show(Request $request, string $definition, SavedReportService $saved): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('reports.view', ResourceContext::household($householdId));

        return view('reporting::reports.show', $saved->open((string) $request->user()->getAuthIdentifier(), $householdId, $definition));
    }

    public function destroy(Request $request, string $definition, SavedReportService $saved): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('reports.view', ResourceContext::household($householdId));
        $saved->delete((string) $request->user()->getAuthIdentifier(), $householdId, $definition);

        return redirect()->route('reports.index')->with('status', 'Laporan tersimpan dihapus.');
    }
}
