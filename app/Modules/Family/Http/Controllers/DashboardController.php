<?php

declare(strict_types=1);

namespace App\Modules\Family\Http\Controllers;

use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Shared\Support\DashboardWidget;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class DashboardController
{
    public function __invoke(Request $request, CurrentHousehold $current, PersonDirectory $people): View
    {
        $householdId = $current->id();
        $userId = (string) $request->user()->id;

        $widgets = [];
        if ($householdId !== null) {
            /** @var list<DashboardWidget> $registered */
            $registered = iterator_to_array(app()->tagged(DashboardWidget::TAG), false);
            usort($registered, fn (DashboardWidget $a, DashboardWidget $b) => $a->order() <=> $b->order());
            foreach ($registered as $widget) {
                $html = $widget->render($householdId, $userId);
                if ($html !== null && $html !== '') {
                    $widgets[] = $html;
                }
            }
        }

        return view('family::dashboard', [
            'household' => $current->view(),
            'members' => $householdId ? $people->membersOf($householdId) : [],
            'widgets' => $widgets,
        ]);
    }
}
