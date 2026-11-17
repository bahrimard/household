<?php

declare(strict_types=1);

namespace App\Modules\Media;

use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Media\Console\VerifyIntegrity;
use App\Modules\Media\Contracts\ActivityDirectory;
use App\Modules\Media\Contracts\MalwareScanner;
use App\Modules\Media\Contracts\MediaLibrary;
use App\Modules\Media\Infrastructure\ActivityReportProvider;
use App\Modules\Media\Infrastructure\ClamAvScanner;
use App\Modules\Media\Infrastructure\DbActivityDirectory;
use App\Modules\Media\Infrastructure\DbMediaLibrary;
use App\Modules\Media\Infrastructure\MediaDashboardWidget;
use App\Modules\Media\Infrastructure\MediaDataExporter;
use App\Modules\Media\Infrastructure\MediaLifecycleListeners;
use App\Modules\Media\Infrastructure\MediaSearchProvider;
use App\Modules\Media\Infrastructure\NullScanner;
use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

final class MediaServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Media';
    }

    public function register(): void
    {
        $this->mergeConfigFrom($this->moduleDir().'/config/media.php', 'media');

        $this->app->bind(MediaLibrary::class, DbMediaLibrary::class);
        $this->app->bind(ActivityDirectory::class, DbActivityDirectory::class);
        $this->app->bind(MalwareScanner::class, fn () => config('media.scanner') === 'clamav'
            ? new ClamAvScanner((string) config('media.clamav.host'), (int) config('media.clamav.port'), (int) config('media.clamav.timeout'))
            : new NullScanner);

        $this->app->singleton(NavRegistry::class);
        $this->app->tag([MediaDataExporter::class], PersonalDataExporter::TAG);
        $this->app->tag([MediaDashboardWidget::class], DashboardWidget::TAG);
        $this->app->tag([MediaSearchProvider::class], SearchProvider::TAG);
        $this->app->tag([ActivityReportProvider::class], ReportProvider::TAG);
    }

    protected function bootModule(): void
    {
        $nav = $this->app->make(NavRegistry::class);
        $nav->add('activities', 'Aktivitas', 'activities.index', 70, 'activities.view', 'activities.*');
        $nav->add('gallery', 'Galeri', 'gallery.index', 80, 'media.view', 'gallery.*');

        Event::listen(UserAnonymized::class, [MediaLifecycleListeners::class, 'onUserAnonymized']);

        if ($this->app->runningInConsole()) {
            $this->commands([VerifyIntegrity::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('media:verify-integrity --limit=200')->dailyAt('03:15')->withoutOverlapping(120);
        });
    }
}
