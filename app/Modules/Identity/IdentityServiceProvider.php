<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Identity\Console\PurgeDeletedAccounts;
use App\Modules\Identity\Contracts\SmsGateway;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Identity\Contracts\UserRegistrar;
use App\Modules\Identity\Http\Middleware\TrackDevice;
use App\Modules\Identity\Infrastructure\EloquentUserDirectory;
use App\Modules\Identity\Infrastructure\LogSmsGateway;
use App\Modules\Identity\Infrastructure\ManagedUserRegistrar;
use App\Shared\Support\ModuleProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;

final class IdentityServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Identity';
    }

    public function register(): void
    {
        $this->app->bind(UserDirectory::class, EloquentUserDirectory::class);
        $this->app->bind(SmsGateway::class, LogSmsGateway::class);
        $this->app->bind(UserRegistrar::class, ManagedUserRegistrar::class);
    }

    protected function bootModule(): void
    {
        $this->app->make(Router::class)->pushMiddlewareToGroup('web', TrackDevice::class);

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeDeletedAccounts::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('identity:purge-deleted-accounts')->dailyAt('02:30');
        });
    }
}
