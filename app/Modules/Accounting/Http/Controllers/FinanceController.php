<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Accounting\Application\ChartSeeder;
use App\Modules\Accounting\Domain\ReportPeriod;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\HouseholdDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Dasar controller keuangan: rumah tangga aktif + otorisasi sisi server pada setiap aksi. */
abstract class FinanceController
{
    use AuthorizesResources;

    public function __construct(protected readonly CurrentHousehold $current) {}

    /** Rumah tangga aktif, setelah memastikan pengguna berizin. Selalu dipanggil di awal setiap aksi. */
    protected function household(string $permission): string
    {
        $id = $this->current->requireId();
        $this->authorizeFor($permission, ResourceContext::household($id));
        view()->share('currency', $this->current->view()->baseCurrency ?? 'IDR');
        view()->share('householdToday', $this->today());

        return $id;
    }

    /** Tanggal hari ini (Y-m-d) di zona waktu rumah tangga aktif, bukan zona waktu server (UTC). */
    protected function today(): string
    {
        $tz = $this->current->view()->timezone ?? 'UTC';

        return CarbonImmutable::now($tz)->format('Y-m-d');
    }

    protected function userId(): string
    {
        return (string) auth()->id();
    }

    protected function allows(string $permission): bool
    {
        return $this->can($permission, ResourceContext::household($this->current->requireId()));
    }

    /** Rumah tangga lama (dibuat sebelum modul ini ada) mendapat COA bawaan saat pertama dibuka. */
    protected function ensureChart(string $householdId): void
    {
        if (! DB::table('accounts')->where('household_id', $householdId)->exists()) {
            $currency = app(HouseholdDirectory::class)->findHousehold($householdId)->baseCurrency ?? 'IDR';
            app(ChartSeeder::class)->seed($householdId, $currency);
        }
    }

    /** Rentang laporan dari query: view (daily|weekly|monthly|yearly|custom), date, from, to. */
    protected function period(Request $request, string $default = 'monthly'): ReportPeriod
    {
        $request->validate([
            'view' => ['nullable', 'in:'.implode(',', ReportPeriod::VIEWS)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        try {
            return ReportPeriod::resolve((string) $request->query('view', $default), $request->query('date'), $request->query('from'), $request->query('to'), $this->today());
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['to' => $e->getMessage()]);
        }
    }
}
