<?php

declare(strict_types=1);

namespace App\Modules\Reporting;

use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Reporting\Application\HealthService;
use App\Modules\Reporting\Application\ReportingUserLifecycle;
use App\Modules\Reporting\Contracts\GoogleCalendarGateway;
use App\Modules\Reporting\Contracts\LiveStreamGateway;
use App\Modules\Reporting\Contracts\YouTubeGateway;
use App\Modules\Reporting\Infrastructure\Fake\FakeGoogleCalendarGateway;
use App\Modules\Reporting\Infrastructure\Fake\FakeLiveStreamGateway;
use App\Modules\Reporting\Infrastructure\Fake\FakeYouTubeGateway;
use App\Modules\Reporting\Infrastructure\Google\ConnectionStore;
use App\Modules\Reporting\Infrastructure\Google\GatewaySelector;
use App\Modules\Reporting\Infrastructure\Google\GoogleApiClient;
use App\Modules\Reporting\Infrastructure\Google\GoogleCredentials;
use App\Modules\Reporting\Infrastructure\Google\GoogleOAuth;
use App\Modules\Reporting\Infrastructure\Google\TokenManager;
use App\Modules\Reporting\Infrastructure\Health\DatabaseProbe;
use App\Modules\Reporting\Infrastructure\Health\QueueProbe;
use App\Modules\Reporting\Infrastructure\Health\RedisProbe;
use App\Modules\Reporting\Infrastructure\ReportingDataExporter;
use App\Modules\Reporting\Infrastructure\RoutingCalendarGateway;
use App\Modules\Reporting\Infrastructure\RoutingLiveStreamGateway;
use App\Modules\Reporting\Infrastructure\RoutingYouTubeGateway;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;
use Illuminate\Support\Facades\Event;

final class ReportingServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Reporting';
    }

    public function register(): void
    {
        // Integrasi Google: adapter nyata (Http) dan palsu (Fake) di balik pemilih per pengguna.
        $this->app->singleton(GoogleCredentials::class);
        $this->app->singleton(ConnectionStore::class);
        $this->app->singleton(TokenManager::class);
        $this->app->singleton(GoogleApiClient::class);
        $this->app->singleton(GoogleOAuth::class);
        $this->app->singleton(GatewaySelector::class);
        $this->app->singleton(FakeGoogleCalendarGateway::class);
        $this->app->singleton(FakeYouTubeGateway::class);
        $this->app->singleton(FakeLiveStreamGateway::class);
        $this->app->bind(GoogleCalendarGateway::class, RoutingCalendarGateway::class);
        $this->app->bind(YouTubeGateway::class, RoutingYouTubeGateway::class);
        $this->app->bind(LiveStreamGateway::class, RoutingLiveStreamGateway::class);

        $this->app->singleton(HealthService::class, fn ($app) => new HealthService([
            $app->make(DatabaseProbe::class), $app->make(RedisProbe::class), $app->make(QueueProbe::class),
        ]));

        $this->app->tag([ReportingDataExporter::class], PersonalDataExporter::TAG);
    }

    protected function bootModule(): void
    {
        Event::listen(UserAnonymized::class, [ReportingUserLifecycle::class, 'onUserAnonymized']);

        $nav = $this->app->make(NavRegistry::class);
        $nav->add('search', 'Pencarian', 'search.index', 15, null, 'search.*');
        $nav->add('reports', 'Laporan', 'reports.index', 92, 'reports.view', 'reports.*');
        $nav->add('settings', 'Pengaturan', 'settings.index', 99, null, 'settings.*');
    }
}
