<?php

declare(strict_types=1);

namespace App\Modules\Planning;

use App\Modules\Family\Events\HouseholdCreated;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Planning\Application\CalendarProvisioner;
use App\Modules\Planning\Application\NotificationService;
use App\Modules\Planning\Console\DispatchReminders;
use App\Modules\Planning\Console\SyncGoogle;
use App\Modules\Planning\Contracts\EventDirectory;
use App\Modules\Planning\Contracts\Notifier;
use App\Modules\Planning\Contracts\UnreadNotificationCounter;
use App\Modules\Planning\Infrastructure\DbEventDirectory;
use App\Modules\Planning\Infrastructure\PlanningDashboardWidget;
use App\Modules\Planning\Infrastructure\PlanningDataExporter;
use App\Modules\Planning\Infrastructure\PlanningLifecycleListeners;
use App\Modules\Planning\Infrastructure\PlanningSearchProvider;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

final class PlanningServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Planning';
    }

    public function register(): void
    {
        $this->app->singleton(NotificationService::class);
        $this->app->bind(Notifier::class, NotificationService::class);
        $this->app->bind(UnreadNotificationCounter::class, NotificationService::class);
        $this->app->bind(EventDirectory::class, DbEventDirectory::class);

        $this->app->singleton(NavRegistry::class);
        $this->app->tag([PlanningDataExporter::class], PersonalDataExporter::TAG);
        $this->app->tag([PlanningDashboardWidget::class], DashboardWidget::TAG);
        $this->app->tag([PlanningSearchProvider::class], SearchProvider::TAG);
    }

    protected function bootModule(): void
    {
        $this->app->make(NavRegistry::class)->add('calendar', 'Kalender', 'calendar.index', 60, 'calendar.view', 'calendar.*');

        Event::listen(HouseholdCreated::class, [CalendarProvisioner::class, 'onHouseholdCreated']);
        Event::listen(UserAnonymized::class, [PlanningLifecycleListeners::class, 'onUserAnonymized']);

        if ($this->app->runningInConsole()) {
            $this->commands([DispatchReminders::class, SyncGoogle::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('planning:dispatch-reminders')->everyMinute()->withoutOverlapping(5);
            $schedule->command('planning:sync-google')->everyThirtyMinutes()->withoutOverlapping(25);
        });
    }
}
