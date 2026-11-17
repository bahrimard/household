<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Infrastructure;

use App\Modules\Reporting\Contracts\ReportProvider;
use App\Modules\Reporting\Data\ReportLink;

final class FinanceReportProvider implements ReportProvider
{
    public function reports(): array
    {
        $m = 'Keuangan';

        return [
            new ReportLink('finance.dashboard', 'Ringkasan keuangan', 'Pemasukan, pengeluaran, arus kas, net worth, dan tingkat tabungan.', 'finance.index', 'finance.view', $m),
            new ReportLink('finance.balance-sheet', 'Neraca', 'Aset, kewajiban, dan ekuitas pada tanggal tertentu.', 'finance.reports.balance-sheet', 'finance.view', $m),
            new ReportLink('finance.income-statement', 'Laba rugi', 'Pendapatan dan beban pada suatu periode.', 'finance.reports.income-statement', 'finance.view', $m),
            new ReportLink('finance.cash-flow', 'Arus kas', 'Penerimaan dan pengeluaran kas (transfer antar kas diabaikan).', 'finance.reports.cash-flow', 'finance.view', $m),
            new ReportLink('finance.trial-balance', 'Neraca saldo', 'Total debit dan kredit per akun.', 'finance.reports.trial-balance', 'finance.view', $m),
            new ReportLink('finance.journal', 'Jurnal umum', 'Semua baris jurnal dengan ID transaksi.', 'finance.reports.journal', 'finance.view', $m),
            new ReportLink('finance.budgets', 'Anggaran vs realisasi', 'Perbandingan anggaran dan realisasi per kategori.', 'finance.budgets.index', 'finance.view', $m),
        ];
    }
}
