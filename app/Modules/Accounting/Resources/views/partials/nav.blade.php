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
<nav class="flex flex-wrap gap-2" aria-label="Menu keuangan">
    @foreach ($links as [$route, $label, $match])
        <a href="{{ route($route) }}" class="tab" @if (request()->routeIs($match)) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
