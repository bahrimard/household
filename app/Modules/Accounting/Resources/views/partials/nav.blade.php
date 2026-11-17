@php
    $links = [
        ['finance.index', 'Ringkasan', 'finance.index'],
        ['finance.transactions.index', 'Transaksi', 'finance.transactions.*'],
        ['finance.accounts.index', 'Bagan akun', 'finance.accounts.*'],
        ['finance.reports.balance-sheet', 'Neraca', 'finance.reports.balance-sheet'],
        ['finance.reports.income-statement', 'Laba rugi', 'finance.reports.income-statement'],
        ['finance.reports.cash-flow', 'Arus kas', 'finance.reports.cash-flow'],
        ['finance.budgets.index', 'Anggaran', 'finance.budgets.*'],
        ['finance.recurring.index', 'Berulang', 'finance.recurring.*'],
        ['finance.reconciliations.index', 'Rekonsiliasi', 'finance.reconciliations.*'],
        ['finance.import.index', 'Impor', 'finance.import.*'],
        ['finance.periods.index', 'Periode', 'finance.periods.*'],
        ['finance.counterparties.index', 'Lawan transaksi', 'finance.counterparties.*'],
    ];
@endphp
<nav class="-mx-1 flex gap-1 overflow-x-auto pb-1 text-sm" aria-label="Menu keuangan">
    @foreach ($links as [$route, $label, $match])
        <a href="{{ route($route) }}" @class(['whitespace-nowrap rounded-lg px-3 py-1.5', 'bg-brand-600 text-white' => request()->routeIs($match), 'bg-white text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50' => ! request()->routeIs($match)])>{{ $label }}</a>
    @endforeach
</nav>
