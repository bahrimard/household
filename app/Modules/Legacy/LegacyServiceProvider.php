<?php

declare(strict_types=1);

namespace App\Modules\Legacy;

use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Legacy\Application\LegacyListeners;
use App\Modules\Legacy\Console\ProcessEmergencyRequests;
use App\Modules\Legacy\Infrastructure\DocumentSearchProvider;
use App\Modules\Legacy\Infrastructure\LegacyDataExporter;
use App\Modules\Legacy\Infrastructure\PendingEmergencyWidget;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

final class LegacyServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Legacy';
    }

    public function register(): void
    {
        $this->app->tag([LegacyDataExporter::class], PersonalDataExporter::TAG);
        $this->app->tag([PendingEmergencyWidget::class], DashboardWidget::TAG);
        $this->app->tag([DocumentSearchProvider::class], SearchProvider::TAG);
    }

    protected function bootModule(): void
    {
        Event::listen(UserAnonymized::class, [LegacyListeners::class, 'onUserAnonymized']);

        $this->app->make(NavRegistry::class)->add('documents', 'Dokumen', 'documents.index', 90, 'documents.view', 'documents.*');

        if ($this->app->runningInConsole()) {
            $this->commands([ProcessEmergencyRequests::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('legacy:process-emergency-requests')->everyFifteenMinutes()->withoutOverlapping();
        });
    }
}
