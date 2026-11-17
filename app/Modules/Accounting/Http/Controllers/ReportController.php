<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Access\Data\ResourceContext;
use App\Modules\Accounting\Application\ExportService;
use App\Modules\Accounting\Application\ReportService;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Shared\Support\PdfReport;
use App\Shared\Support\Spreadsheet\TabularExport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Laporan keuangan: tampilan HTML, ekspor XLSX/CSV, dan PDF (neraca, laba rugi). Seluruhnya dihitung dari jurnal. */
final class ReportController extends FinanceController
{
    public function __construct(
        CurrentHousehold $current,
        private readonly ReportService $reports,
        private readonly ExportService $exports,
        private readonly Auditor $auditor,
    ) {
        parent::__construct($current);
    }

    public function dashboard(Request $request): View
    {
        $h = $this->household('finance.view');
        $this->ensureChart($h);
        $period = $this->period($request);

        return view('accounting::dashboard', [
            'summary' => $this->reports->dashboard($h, $period->from, $period->to), 'period' => $period,
            'currency' => $this->current->view()->baseCurrency ?? 'IDR', 'canRecord' => $this->allows('finance.record'),
        ]);
    }

    public function balanceSheet(Request $request): View|BinaryFileResponse|Response
    {
        $h = $this->household('finance.view');
        $asOf = $this->asOf($request);
        $format = $this->format($request, ['html', 'xlsx', 'csv', 'pdf']);

        if ($format === 'html') {
            return view('accounting::reports.balance-sheet', ['bs' => $this->reports->balanceSheet($h, $asOf), 'asOf' => $asOf, 'canExport' => $this->allows('finance.export')]);
        }
        $this->authorizeFor('finance.export', ResourceContext::household($h));
        $this->auditor->record('finance.export', $h, 'report', null, ['report' => 'balance_sheet', 'format' => $format], $this->userId());

        if ($format === 'pdf') {
            return PdfReport::download('accounting::pdf.balance-sheet', ['bs' => $this->reports->balanceSheet($h, $asOf), 'asOf' => $asOf, 'household' => $this->current->view()], "neraca-{$asOf}.pdf");
        }
        $t = $this->exports->balanceSheet($h, $asOf);

        return TabularExport::download("neraca-{$asOf}", $format, $t['headers'], $t['rows'], $t['sheet']);
    }

    public function incomeStatement(Request $request): View|BinaryFileResponse|Response
    {
        $h = $this->household('finance.view');
        $period = $this->period($request);
        $format = $this->format($request, ['html', 'xlsx', 'csv', 'pdf']);

        if ($format === 'html') {
            return view('accounting::reports.income-statement', ['is' => $this->reports->incomeStatement($h, $period->from, $period->to), 'period' => $period, 'canExport' => $this->allows('finance.export')]);
        }
        $this->authorizeFor('finance.export', ResourceContext::household($h));
        $this->auditor->record('finance.export', $h, 'report', null, ['report' => 'income_statement', 'format' => $format], $this->userId());

        if ($format === 'pdf') {
            return PdfReport::download('accounting::pdf.income-statement', ['is' => $this->reports->incomeStatement($h, $period->from, $period->to), 'period' => $period, 'household' => $this->current->view()], "laba-rugi-{$period->from}-{$period->to}.pdf");
        }
        $t = $this->exports->incomeStatement($h, $period->from, $period->to);

        return TabularExport::download("laba-rugi-{$period->from}-{$period->to}", $format, $t['headers'], $t['rows'], $t['sheet']);
    }

    public function cashFlow(Request $request): View|BinaryFileResponse
    {
        $h = $this->household('finance.view');
        $period = $this->period($request);
        $format = $this->format($request, ['html', 'xlsx', 'csv']);

        if ($format === 'html') {
            return view('accounting::reports.cash-flow', ['cf' => $this->reports->cashFlow($h, $period->from, $period->to), 'period' => $period, 'canExport' => $this->allows('finance.export')]);
        }
        $this->authorizeFor('finance.export', ResourceContext::household($h));
        $this->auditor->record('finance.export', $h, 'report', null, ['report' => 'cash_flow', 'format' => $format], $this->userId());
        $t = $this->exports->cashFlow($h, $period->from, $period->to);

        return TabularExport::download("arus-kas-{$period->from}-{$period->to}", $format, $t['headers'], $t['rows'], $t['sheet']);
    }

    public function trialBalance(Request $request): View
    {
        $h = $this->household('finance.view');
        $asOf = $this->asOf($request);

        return view('accounting::reports.trial-balance', ['tb' => $this->reports->trialBalance($h, $asOf), 'asOf' => $asOf]);
    }

    public function journal(Request $request): View|BinaryFileResponse
    {
        $h = $this->household('finance.view');
        $period = $this->period($request);
        $format = $this->format($request, ['html', 'xlsx', 'csv']);

        if ($format === 'html') {
            return view('accounting::reports.journal', ['rows' => array_slice($this->reports->journalRows($h, $period->from, $period->to), 0, 1000), 'period' => $period, 'canExport' => $this->allows('finance.export')]);
        }
        $this->authorizeFor('finance.export', ResourceContext::household($h));
        $this->auditor->record('finance.export', $h, 'report', null, ['report' => 'journal', 'format' => $format], $this->userId());
        $t = $this->exports->journal($h, $period->from, $period->to);

        return TabularExport::download("jurnal-{$period->from}-{$period->to}", $format, $t['headers'], $t['rows'], $t['sheet']);
    }

    public function ledger(Request $request, string $account): BinaryFileResponse
    {
        $h = $this->household('finance.export');
        $format = $this->format($request, ['xlsx', 'csv']);
        $range = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $from = $range['from'] ?? '1970-01-01';
        $to = $range['to'] ?? $this->today();
        $t = $this->exports->ledger($h, $account, $from, $to);
        $this->auditor->record('finance.export', $h, 'report', null, ['report' => 'ledger', 'format' => $format], $this->userId());

        return TabularExport::download("buku-besar-{$from}-{$to}", $format, $t['headers'], $t['rows'], $t['sheet']);
    }

    private function asOf(Request $request): string
    {
        return $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']])['as_of'] ?? $this->today();
    }

    /** @param  list<string>  $allowed */
    private function format(Request $request, array $allowed): string
    {
        return $request->validate(['format' => ['nullable', 'in:'.implode(',', $allowed)]])['format'] ?? $allowed[0];
    }
}
