<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Identity\Application\GoogleLogin;
use App\Modules\Identity\Console\PurgeDeletedAccounts;
use App\Modules\Identity\Contracts\GoogleSignIn;
use App\Modules\Identity\Contracts\SmsGateway;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Identity\Contracts\UserRegistrar;
use App\Modules\Identity\Http\Middleware\TrackDevice;
use App\Modules\Identity\Infrastructure\EloquentUserDirectory;
use App\Modules\Identity\Infrastructure\LogSmsGateway;
use App\Modules\Identity\Infrastructure\ManagedUserRegistrar;
use App\Shared\Support\ModuleProvider;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\View;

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
        $this->app->bind(GoogleSignIn::class, GoogleLogin::class);
    }

    protected function bootModule(): void
    {
        View::composer(['identity::auth.login', 'identity::auth.register'], function ($view) {
            $view->with('googleEnabled', $this->app->make(GoogleSignIn::class)->enabled());
        });

        $this->app->make(Router::class)->pushMiddlewareToGroup('web', TrackDevice::class);

        // Email verifikasi berbahasa Indonesia (bawaan framework berbahasa Inggris).
        VerifyEmail::toMailUsing(static fn (object $notifiable, string $url): MailMessage => (new MailMessage)
            ->subject('Verifikasi alamat email Anda')
            ->markdown('identity::mail.verify-email', [
                'name' => (string) ($notifiable->name ?? ''),
                'url' => $url,
                'expireMinutes' => (int) config('auth.verification.expire', 60),
            ]));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeDeletedAccounts::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('identity:purge-deleted-accounts')->dailyAt('02:30');
        });
    }
}
