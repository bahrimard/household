<?php

declare(strict_types=1);

namespace App\Modules\Assets;

use App\Modules\Assets\Application\UserAnonymizedListener;
use App\Modules\Assets\Console\RunDepreciation;
use App\Modules\Assets\Infrastructure\AssetsDashboardWidget;
use App\Modules\Assets\Infrastructure\AssetsDataExporter;
use App\Modules\Assets\Infrastructure\AssetsReportProvider;
use App\Modules\Assets\Infrastructure\AssetsSearchProvider;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

final class AssetsServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Assets';
    }

    public function register(): void
    {
        $this->app->singleton(NavRegistry::class);
        $this->app->tag([AssetsDashboardWidget::class], DashboardWidget::TAG);
        $this->app->tag([AssetsSearchProvider::class], SearchProvider::TAG);
        $this->app->tag([AssetsReportProvider::class], ReportProvider::TAG);
        $this->app->tag([AssetsDataExporter::class], PersonalDataExporter::TAG);
    }

    protected function bootModule(): void
    {
        Event::listen(UserAnonymized::class, [UserAnonymizedListener::class, 'handle']);

        $this->app->make(NavRegistry::class)->add('assets', 'Aset', 'assets.index', 40, 'assets.view', 'assets.*');

        if ($this->app->runningInConsole()) {
            $this->commands([RunDepreciation::class]);
        }

        // Penyusutan bulanan: tanggal 1 pukul 02:00 memposting semua periode yang sudah berakhir (idempoten).
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('assets:run-depreciation')->monthlyOn(1, '02:00');
        });
    }
}
