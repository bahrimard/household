<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Contracts\JournalPoster;
use App\Modules\Accounting\Data\AccountView;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Data\PostJournal;
use App\Modules\Assets\Domain\DisposalCalculator;
use App\Modules\Assets\Domain\Money;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetDisposal;
use App\Modules\Assets\Models\DepreciationSchedule;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Penjualan/pelepasan aset (PRD §7.4): catch-up penyusutan sampai tanggal pelepasan, hitung laba/rugi, posting jurnal
 * pelepasan (tipe asset_disposal), tandai sisa jadwal `skipped`, ubah status aset. Pelepasan ganda ditolak.
 *
 * Konvensi: tidak ada penyusutan parsial untuk bulan pelepasan; hanya periode yang berakhir pada atau sebelum
 * tanggal pelepasan yang disusutkan (lihat BookValueCalculator).
 */
final class DisposalService
{
    private const TYPES = ['sold' => Asset::SOLD, 'disposed' => Asset::DISPOSED, 'written_off' => Asset::WRITTEN_OFF];

    public function __construct(
        private readonly AccountDirectory $accounts,
        private readonly JournalPoster $poster,
        private readonly DepreciationRunner $runner,
        private readonly AssetAccounts $assetAccounts,
        private readonly HouseholdDirectory $households,
        private readonly Auditor $auditor,
    ) {}

    /**
     * Pratinjau jurnal pelepasan tanpa menulis apa pun.
     *
     * @param  array<string, mixed>  $data
     * @return array{disposed_on: string, accumulated: string, book_value: string, net_proceeds: string, gain_loss: string, journal: list<array{account: string, code: string, debit: string, credit: string}>, pending_periods: int}
     */
    public function preview(Asset $asset, array $data): array
    {
        $input = $this->input($asset, $data);
        $accumulated = $this->accumulatedUpTo($asset->id, $input['disposed_on']);
        $calc = DisposalCalculator::compute($asset->acquisition_cost, $accumulated, $input['proceeds'], $input['selling_costs']);
        $accounts = $this->accountMap($asset, $input['proceeds_account_id'], $calc['lines']);

        $journal = [];
        foreach ($calc['lines'] as $line) {
            $account = $accounts[$line['role']];
            $journal[] = ['account' => $account->name, 'code' => $account->code, 'debit' => $line['debit'], 'credit' => $line['credit']];
        }

        return [
            'disposed_on' => $input['disposed_on'], 'accumulated' => $accumulated, 'book_value' => $calc['book_value'],
            'net_proceeds' => $calc['net_proceeds'], 'gain_loss' => $calc['gain_loss'], 'journal' => $journal,
            'pending_periods' => DepreciationSchedule::query()->where('asset_id', $asset->id)->where('status', DepreciationSchedule::SCHEDULED)->where('period_end', '<=', $input['disposed_on'])->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  disposed_on, proceeds, selling_costs, proceeds_account_id, disposal_type, counterparty, notes
     *
     * @throws DomainRuleViolation
     */
    public function dispose(string $householdId, string $userId, string $assetId, array $data): AssetDisposal
    {
        return DB::transaction(function () use ($householdId, $userId, $assetId, $data) {
            // Kunci aset lebih dulu (urutan kunci sama dengan DepreciationRunner): dua pelepasan serentak berurutan.
            $asset = Asset::query()->where('household_id', $householdId)->whereKey($assetId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Aset tidak ditemukan.');
            if (! $asset->isActive() || AssetDisposal::query()->where('asset_id', $asset->id)->exists()) {
                throw new DomainRuleViolation('Aset ini sudah dilepas atau dijual dan tidak dapat dilepas lagi.');
            }

            $input = $this->input($asset, $data);
            $lastPosted = DepreciationSchedule::query()->where('asset_id', $asset->id)->where('status', DepreciationSchedule::POSTED)->max('period_end');
            if ($lastPosted !== null && substr((string) $lastPosted, 0, 10) > $input['disposed_on']) {
                throw new DomainRuleViolation('Tanggal pelepasan tidak boleh sebelum penyusutan terakhir yang sudah diposting ('.substr((string) $lastPosted, 0, 10).').', 'disposed_on');
            }

            // 1. Catch-up penyusutan sampai tanggal pelepasan (gagal bila ada periode terkunci).
            $this->runner->postDueForAsset($asset, $input['disposed_on'], $userId);

            // 2. Laba/rugi dari akumulasi yang benar-benar sudah diposting.
            $accumulated = $this->postedAccumulated($asset->id);
            $calc = DisposalCalculator::compute($asset->acquisition_cost, $accumulated, $input['proceeds'], $input['selling_costs']);
            $accounts = $this->accountMap($asset, $input['proceeds_account_id'], $calc['lines']);

            // 3. Jurnal pelepasan.
            $lines = array_map(fn (array $l) => new JournalLineData($accounts[$l['role']]->id, debit: $l['debit'], credit: $l['credit'], memo: $this->memo($l['role'], $asset)), $calc['lines']);
            $posted = $this->poster->post(new PostJournal(
                householdId: $householdId,
                entryDate: $input['disposed_on'],
                description: ($input['disposal_type'] === 'sold' ? 'Penjualan aset: ' : 'Pelepasan aset: ').$asset->ledgerLabel(),
                transactionType: 'asset_disposal',
                lines: $lines,
                userId: $userId,
                idempotencyKey: 'asset-disposal:'.$asset->id,
                reference: $input['counterparty'],
                sourceType: 'asset',
                sourceId: $asset->id,
            ));

            // 4. Sisa jadwal dilewati; status aset berubah.
            DepreciationSchedule::query()->where('asset_id', $asset->id)->where('status', DepreciationSchedule::SCHEDULED)
                ->update(['status' => DepreciationSchedule::SKIPPED, 'skip_reason' => 'Aset dilepas pada '.$input['disposed_on'], 'updated_at' => now()]);
            $disposal = AssetDisposal::query()->create([
                'asset_id' => $asset->id, 'household_id' => $householdId, 'disposed_on' => $input['disposed_on'],
                'disposal_type' => $input['disposal_type'], 'proceeds' => $input['proceeds'], 'selling_costs' => $input['selling_costs'],
                'accumulated_at_disposal' => $accumulated, 'book_value_at_disposal' => $calc['book_value'], 'gain_loss' => $calc['gain_loss'],
                'proceeds_account_id' => $input['proceeds_account_id'], 'counterparty' => $input['counterparty'],
                'transaction_id' => $posted->transactionId, 'journal_entry_id' => $posted->journalEntryId, 'notes' => $input['notes'], 'created_by' => $userId,
            ]);
            $asset->forceFill(['status' => self::TYPES[$input['disposal_type']]])->save();

            $this->auditor->record('assets.asset.disposed', $householdId, 'asset', $asset->id, [
                'type' => $input['disposal_type'], 'proceeds' => $input['proceeds'], 'gain_loss' => $calc['gain_loss'],
                'book_value' => $calc['book_value'], 'journal_entry_id' => $posted->journalEntryId,
            ], $userId);

            return $disposal;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{disposed_on: string, proceeds: string, selling_costs: string, proceeds_account_id: ?string, disposal_type: string, counterparty: ?string, notes: ?string}
     */
    private function input(Asset $asset, array $data): array
    {
        $date = (string) ($data['disposed_on'] ?? '');
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new DomainRuleViolation('Tanggal pelepasan harus berformat Y-m-d.', 'disposed_on');
        }
        if ($date < $asset->acquisition_date->format('Y-m-d')) {
            throw new DomainRuleViolation('Tanggal pelepasan tidak boleh sebelum tanggal perolehan.', 'disposed_on');
        }
        $household = $this->households->findHousehold($asset->household_id);
        $today = CarbonImmutable::now($household->timezone ?? 'UTC')->format('Y-m-d');
        if ($date > $today) {
            throw new DomainRuleViolation('Tanggal pelepasan tidak boleh di masa depan.', 'disposed_on');
        }

        $proceeds = Money::parse(($data['proceeds'] ?? '') === '' ? '0' : $data['proceeds'], 'proceeds');
        $costs = Money::parse(($data['selling_costs'] ?? '') === '' ? '0' : $data['selling_costs'], 'selling_costs');
        $type = (string) (($data['disposal_type'] ?? '') !== '' ? $data['disposal_type'] : (Decimal::cmp($proceeds, '0') > 0 ? 'sold' : 'disposed'));
        if (! isset(self::TYPES[$type])) {
            throw new DomainRuleViolation('Jenis pelepasan harus sold, disposed, atau written_off.', 'disposal_type');
        }
        if ($type === 'sold' && Decimal::cmp($proceeds, '0') <= 0) {
            throw new DomainRuleViolation('Penjualan harus memiliki harga jual lebih dari nol; gunakan jenis "dilepas" atau "dihapuskan" bila tanpa hasil.', 'proceeds');
        }
        if (Decimal::cmp($costs, $proceeds) > 0) {
            throw new DomainRuleViolation('Biaya penjualan tidak boleh melebihi harga jual.', 'selling_costs');
        }

        $account = null;
        if (Decimal::cmp(Decimal::sub($proceeds, $costs), '0') > 0) {
            $view = $this->accounts->find($asset->household_id, (string) ($data['proceeds_account_id'] ?? ''))
                ?? throw new DomainRuleViolation('Akun penerimaan hasil penjualan wajib dipilih dari rumah tangga ini.', 'proceeds_account_id');
            if ($view->type !== 'asset' || ! $view->isPostable || $view->isContra || $view->id === $asset->asset_account_id) {
                throw new DomainRuleViolation('Akun penerimaan harus akun aset (kas/bank/piutang) yang dapat diposting dan bukan akun aset yang dilepas.', 'proceeds_account_id');
            }
            $account = $view->id;
        }

        $counterparty = trim((string) ($data['counterparty'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));
        if (mb_strlen($counterparty) > 150 || mb_strlen($notes) > 5000) {
            throw new DomainRuleViolation('Nama pembeli maksimal 150 karakter dan catatan maksimal 5000 karakter.', 'counterparty');
        }

        return [
            'disposed_on' => $date, 'proceeds' => $proceeds, 'selling_costs' => $costs, 'proceeds_account_id' => $account,
            'disposal_type' => $type, 'counterparty' => $counterparty === '' ? null : $counterparty, 'notes' => $notes === '' ? null : $notes,
        ];
    }

    /** Akumulasi yang akan dicapai setelah catch-up (baris posted + scheduled yang jatuh tempo pada tanggal itu). */
    private function accumulatedUpTo(string $assetId, string $date): string
    {
        $sum = DepreciationSchedule::query()->where('asset_id', $assetId)->whereIn('status', [DepreciationSchedule::POSTED, DepreciationSchedule::SCHEDULED])
            ->where('period_end', '<=', $date)->sum('amount');

        return Decimal::normalize((string) ($sum ?: '0'));
    }

    private function postedAccumulated(string $assetId): string
    {
        $sum = DepreciationSchedule::query()->where('asset_id', $assetId)->where('status', DepreciationSchedule::POSTED)->sum('amount');

        return Decimal::normalize((string) ($sum ?: '0'));
    }

    /**
     * @param  list<array{role: string, debit: string, credit: string}>  $lines
     * @return array<string, AccountView>
     */
    private function accountMap(Asset $asset, ?string $proceedsAccountId, array $lines): array
    {
        $special = $this->assetAccounts->ensure($asset->household_id);
        $map = [
            DisposalCalculator::ROLE_ACCUMULATED => $this->accounts->find($asset->household_id, (string) ($asset->accumulated_account_id ?? $special['accumulated']->id)) ?? $special['accumulated'],
            DisposalCalculator::ROLE_LOSS => $special['loss'],
            DisposalCalculator::ROLE_GAIN => $special['gain'],
            DisposalCalculator::ROLE_ASSET => $this->accounts->find($asset->household_id, $asset->asset_account_id)
                ?? throw new DomainRuleViolation('Akun aset tidak ditemukan.'),
        ];
        if ($proceedsAccountId !== null) {
            $map[DisposalCalculator::ROLE_PROCEEDS] = $this->accounts->find($asset->household_id, $proceedsAccountId)
                ?? throw new DomainRuleViolation('Akun penerimaan tidak ditemukan.', 'proceeds_account_id');
        }

        return $map;
    }

    private function memo(string $role, Asset $asset): string
    {
        return match ($role) {
            DisposalCalculator::ROLE_PROCEEDS => 'Hasil pelepasan '.$asset->ledgerLabel(),
            DisposalCalculator::ROLE_ACCUMULATED => 'Penghapusan akumulasi penyusutan '.$asset->ledgerLabel(),
            DisposalCalculator::ROLE_LOSS => 'Rugi pelepasan '.$asset->ledgerLabel(),
            DisposalCalculator::ROLE_GAIN => 'Laba pelepasan '.$asset->ledgerLabel(),
            default => 'Penghapusan aset '.$asset->ledgerLabel(),
        };
    }
}
