<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Models\Account;
use App\Shared\Domain\DomainRuleViolation;

/**
 * Menyusun tabel (judul + baris) untuk ekspor XLSX/CSV (PRD §6.7). Hirarki akun dijaga lewat kolom Level dan Jalur Akun,
 * dan setiap baris memuat ID transaksi/jurnal untuk ketertelusuran. Uang berupa string desimal presisi 4.
 *
 * @phpstan-type Table array{headers: list<string>, rows: list<list<scalar|null>>, sheet: string}
 */
final class ExportService
{
    public function __construct(private readonly ReportService $reports) {}

    /** @return Table */
    public function ledger(string $householdId, string $accountId, string $from, string $to): array
    {
        $ledger = $this->reports->ledger($householdId, $accountId, $from, $to) ?? throw new DomainRuleViolation('Akun tidak ditemukan.');
        $path = $this->reports->accountPaths($householdId)[$accountId] ?? $ledger['account']['name'];
        $rows = [['', '', '', 'Saldo awal', '', '', $ledger['opening'], $ledger['account']['code'], $path]];
        foreach ($ledger['rows'] as $r) {
            $rows[] = [$r['date'], $r['transaction_id'], $r['journal_entry_id'], $r['description'], $r['debit'], $r['credit'], $r['balance'], $r['account_code'], $path];
        }
        $rows[] = ['', '', '', 'Saldo akhir', $ledger['total_debit'], $ledger['total_credit'], $ledger['closing'], $ledger['account']['code'], $path];

        return ['headers' => ['Tanggal', 'ID Transaksi', 'ID Jurnal', 'Deskripsi', 'Debit', 'Kredit', 'Saldo', 'Kode Akun', 'Jalur Akun'], 'rows' => $rows, 'sheet' => 'Buku Besar'];
    }

    /** @return Table */
    public function journal(string $householdId, string $from, string $to): array
    {
        $rows = [];
        foreach ($this->reports->journalRows($householdId, $from, $to) as $r) {
            $rows[] = [$r['date'], $r['transaction_id'], $r['journal_entry_id'], $r['type'], $r['status'], $r['description'], $r['reference'],
                $r['account_code'], $r['account_name'], $r['account_path'], $r['debit'], $r['credit'], $r['memo'], $r['is_reversal'] ? 'ya' : 'tidak'];
        }

        return [
            'headers' => ['Tanggal', 'ID Transaksi', 'ID Jurnal', 'Tipe', 'Status', 'Deskripsi', 'Referensi', 'Kode Akun', 'Nama Akun', 'Jalur Akun', 'Debit', 'Kredit', 'Memo', 'Pembalik'],
            'rows' => $rows, 'sheet' => 'Jurnal',
        ];
    }

    /** @return Table */
    public function balanceSheet(string $householdId, string $asOf): array
    {
        $bs = $this->reports->balanceSheet($householdId, $asOf);
        $paths = $this->reports->accountPaths($householdId);
        $rows = [];
        foreach (['assets' => 'Aset', 'liabilities' => 'Kewajiban', 'equity' => 'Ekuitas'] as $key => $label) {
            foreach ($bs[$key] as $r) {
                $rows[] = [$label, $r['code'], $r['name'], $r['depth'], $paths[$r['id']] ?? $r['name'], $r['own'], $r['total']];
            }
        }
        $rows[] = ['Ekuitas', '', 'Laba berjalan', 0, 'Laba berjalan', $bs['current_earnings'], $bs['current_earnings']];
        $rows[] = ['Total', '', 'Total Aset', 0, '', '', $bs['total_assets']];
        $rows[] = ['Total', '', 'Total Kewajiban', 0, '', '', $bs['total_liabilities']];
        $rows[] = ['Total', '', 'Total Ekuitas', 0, '', '', $bs['total_equity']];
        $rows[] = ['Total', '', 'Kekayaan Bersih (Aset − Kewajiban)', 0, '', '', $bs['net_worth']];

        return ['headers' => ['Kelompok', 'Kode', 'Akun', 'Level', 'Jalur Akun', 'Saldo Sendiri', 'Total (termasuk sub-akun)'], 'rows' => $rows, 'sheet' => 'Neraca '.$asOf];
    }

    /** @return Table */
    public function incomeStatement(string $householdId, string $from, string $to): array
    {
        $is = $this->reports->incomeStatement($householdId, $from, $to);
        $paths = $this->reports->accountPaths($householdId);
        $rows = [];
        foreach (['income' => 'Pendapatan', 'expenses' => 'Beban'] as $key => $label) {
            foreach ($is[$key] as $r) {
                $rows[] = [$label, $r['code'], $r['name'], $r['depth'], $paths[$r['id']] ?? $r['name'], $r['own'], $r['total']];
            }
        }
        $rows[] = ['Total', '', 'Total Pendapatan', 0, '', '', $is['total_income']];
        $rows[] = ['Total', '', 'Total Beban', 0, '', '', $is['total_expenses']];
        $rows[] = ['Total', '', 'Laba/Rugi Bersih', 0, '', '', $is['net']];

        return ['headers' => ['Kelompok', 'Kode', 'Akun', 'Level', 'Jalur Akun', 'Saldo Sendiri', 'Total (termasuk sub-akun)'], 'rows' => $rows, 'sheet' => 'Laba Rugi'];
    }

    /** @return Table */
    public function cashFlow(string $householdId, string $from, string $to): array
    {
        $cf = $this->reports->cashFlow($householdId, $from, $to);
        $labels = ['operating' => 'Operasional', 'investing' => 'Investasi', 'financing' => 'Pendanaan'];
        $rows = [['Saldo kas awal', '', '', $cf['opening']]];
        foreach ($labels as $key => $label) {
            foreach ($cf['sections'][$key]['items'] as $i) {
                $rows[] = [$label, $i['code'], $i['name'], $i['amount']];
            }
            $rows[] = ["Total {$label}", '', '', $cf['sections'][$key]['total']];
        }
        $rows[] = ['Arus kas bersih', '', '', $cf['net']];
        $rows[] = ['Saldo kas akhir', '', '', $cf['closing']];

        return ['headers' => ['Kelompok', 'Kode Akun', 'Akun lawan', 'Jumlah'], 'rows' => $rows, 'sheet' => 'Arus Kas'];
    }

    /** @return Table bagan akun (dapat diimpor kembali) */
    public function chart(string $householdId): array
    {
        $accounts = Account::query()->where('household_id', $householdId)->orderBy('code')->get();
        $codes = $accounts->pluck('code', 'id');
        $rows = $accounts->map(fn (Account $a) => [
            $a->code, $a->name, $a->type, $a->parent_id !== null ? ($codes[$a->parent_id] ?? '') : '',
            $a->is_postable ? 'ya' : 'tidak', $a->is_cash ? 'ya' : 'tidak', $a->is_contra ? 'ya' : 'tidak', $a->is_active ? 'ya' : 'tidak',
        ])->all();

        return ['headers' => ['Kode', 'Nama', 'Tipe', 'Kode Induk', 'Dapat Diposting', 'Kas/Bank', 'Kontra', 'Aktif'], 'rows' => $rows, 'sheet' => 'Bagan Akun'];
    }
}
