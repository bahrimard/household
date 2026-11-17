<?php

declare(strict_types=1);

namespace App\Modules\Accounting;

use App\Modules\Accounting\Application\ChartSeeder;
use App\Modules\Accounting\Application\PostingService;
use App\Modules\Accounting\Application\UserAnonymizedListener;
use App\Modules\Accounting\Console\RunRecurringTransactions;
use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Contracts\ActivityExpenseReader;
use App\Modules\Accounting\Contracts\JournalPoster;
use App\Modules\Accounting\Contracts\TransactionReader;
use App\Modules\Accounting\Infrastructure\AccountingDataExporter;
use App\Modules\Accounting\Infrastructure\EloquentAccountDirectory;
use App\Modules\Accounting\Infrastructure\EloquentActivityExpenseReader;
use App\Modules\Accounting\Infrastructure\EloquentTransactionReader;
use App\Modules\Accounting\Infrastructure\FinanceDashboardWidget;
use App\Modules\Accounting\Infrastructure\FinanceReportProvider;
use App\Modules\Accounting\Infrastructure\FinanceSearchProvider;
use App\Modules\Family\Events\HouseholdCreated;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

final class AccountingServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Accounting';
    }

    public function register(): void
    {
        // Kontrak lintas modul (dipakai Assets, Media, dst.).
        $this->app->bind(JournalPoster::class, PostingService::class);
        $this->app->bind(AccountDirectory::class, EloquentAccountDirectory::class);
        $this->app->bind(TransactionReader::class, EloquentTransactionReader::class);
        $this->app->bind(ActivityExpenseReader::class, EloquentActivityExpenseReader::class);

        $this->app->singleton(NavRegistry::class);
        $this->app->tag([FinanceDashboardWidget::class], DashboardWidget::TAG);
        $this->app->tag([FinanceSearchProvider::class], SearchProvider::TAG);
        $this->app->tag([FinanceReportProvider::class], ReportProvider::TAG);
        $this->app->tag([AccountingDataExporter::class], PersonalDataExporter::TAG);
    }

    protected function bootModule(): void
    {
        Event::listen(HouseholdCreated::class, [ChartSeeder::class, 'onHouseholdCreated']);
        Event::listen(UserAnonymized::class, [UserAnonymizedListener::class, 'handle']);

        $this->app->make(NavRegistry::class)->add('finance', 'Keuangan', 'finance.index', 30, 'finance.view', 'finance.*');

        if ($this->app->runningInConsole()) {
            $this->commands([RunRecurringTransactions::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('accounting:run-recurring')->dailyAt('01:30');
        });
    }
}
