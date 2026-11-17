<?php

declare(strict_types=1);

namespace App\Modules\Location;

use App\Modules\Family\Events\MemberRemoved;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Location\Application\LocationMembershipLifecycle;
use App\Modules\Location\Application\LocationUserLifecycle;
use App\Modules\Location\Console\PurgeOldLocations;
use App\Modules\Location\Infrastructure\LocationDataExporter;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

final class LocationServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Location';
    }

    public function register(): void
    {
        $this->app->tag([LocationDataExporter::class], PersonalDataExporter::TAG);
    }

    protected function bootModule(): void
    {
        Event::listen(UserAnonymized::class, [LocationUserLifecycle::class, 'onUserAnonymized']);
        Event::listen(MemberRemoved::class, [LocationMembershipLifecycle::class, 'onMemberRemoved']);

        $this->app->make(NavRegistry::class)->add('location', 'Keluarga Aman', 'location.index', 85, 'location.share', 'location.*');

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeOldLocations::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('location:purge-old')->dailyAt('03:15');
        });
    }
}
