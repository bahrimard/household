<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Contracts\JournalPoster;
use App\Modules\Accounting\Contracts\TransactionReader;
use App\Modules\Accounting\Data\AccountView;
use App\Modules\Accounting\Data\JournalLineData;
use App\Modules\Accounting\Data\PostJournal;
use App\Modules\Assets\Domain\AssetCondition;
use App\Modules\Assets\Domain\DepreciationMethod;
use App\Modules\Assets\Domain\DepreciationScheduler;
use App\Modules\Assets\Domain\Money;
use App\Modules\Assets\Domain\OwnershipRules;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetCategory;
use App\Modules\Assets\Models\AssetOwner;
use App\Modules\Assets\Models\DepreciationSchedule;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Data\HouseholdView;
use App\Shared\Domain\Decimal;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Use case aset: akuisisi baru (aset + jurnal + jadwal), pendaftaran dari transaksi pembelian yang sudah ada
 * (PRD §14.1, tanpa jurnal ganda), perubahan data, kepemilikan, dan revisi estimasi penyusutan.
 * Setiap operasi menulis berlangsung dalam satu DB::transaction bersama jurnalnya.
 */
final class AssetService
{
    public function __construct(
        private readonly AccountDirectory $accounts,
        private readonly JournalPoster $poster,
        private readonly TransactionReader $transactions,
        private readonly HouseholdDirectory $households,
        private readonly MembershipLookup $memberships,
        private readonly AssetAccounts $assetAccounts,
        private readonly CategoryService $categories,
        private readonly DepreciationPlanner $planner,
        private readonly Auditor $auditor,
    ) {}

    public function find(string $householdId, string $assetId): ?Asset
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $assetId) !== 1) {
            return null;
        }

        return Asset::query()->where('household_id', $householdId)->whereKey($assetId)->first();
    }

    /**
     * Akuisisi baru: membuat aset, memposting Dr akun aset / Cr akun pembayaran (tipe asset_acquisition), menautkan
     * transaksinya, dan membentuk jadwal penyusutan. Idempoten bila $idempotencyKey sama (mengembalikan aset yang sama).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Asset, 1: bool} [aset, dibuat baru?]
     *
     * @throws DomainRuleViolation
     */
    public function acquire(string $householdId, string $userId, array $data, ?string $idempotencyKey = null): array
    {
        $key = $idempotencyKey !== null && $idempotencyKey !== '' ? $idempotencyKey : null;
        if ($key !== null && mb_strlen($key) > 100) {
            throw new DomainRuleViolation('Idempotency key maksimal 100 karakter.', 'idempotency_key');
        }
        $household = $this->household($householdId);
        $category = $this->category($householdId, (string) ($data['category_id'] ?? ''));
        $cost = Money::parsePositive($data['acquisition_cost'] ?? null, 'acquisition_cost');
        $date = $this->date($data['acquisition_date'] ?? null, 'acquisition_date');
        $attrs = $this->attributes($householdId, $household, $category, $data, $cost, $date);

        $assetAccount = $this->assetAccount($householdId, $category, $data['asset_account_id'] ?? null);
        $payment = $this->accounts->find($householdId, (string) ($data['payment_account_id'] ?? ''))
            ?? throw new DomainRuleViolation('Akun pembayaran wajib dipilih dari rumah tangga ini.', 'payment_account_id');
        if (! in_array($payment->type, ['asset', 'liability'], true) || ! $payment->isPostable || $payment->id === $assetAccount->id) {
            throw new DomainRuleViolation('Akun pembayaran harus akun kas/bank (aset) atau kewajiban yang dapat diposting, dan berbeda dari akun aset.', 'payment_account_id');
        }
        $owners = $this->owners($householdId, $data['owners'] ?? [], $attrs['classification']);

        return DB::transaction(function () use ($householdId, $userId, $key, $attrs, $assetAccount, $payment, $owners, $category) {
            if ($key !== null) {
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['asset:'.$householdId.':'.$key]);
                $existing = Asset::query()->where('household_id', $householdId)->where('idempotency_key', $key)->first();
                if ($existing !== null) {
                    return [$existing, false];
                }
            }

            $special = $this->assetAccounts->ensure($householdId);
            $asset = Asset::query()->create($attrs + [
                'household_id' => $householdId, 'category_id' => $category->id, 'asset_account_id' => $assetAccount->id,
                'accumulated_account_id' => $special['accumulated']->id, 'expense_account_id' => $special['expense']->id,
                'idempotency_key' => $key, 'created_by' => $userId, 'status' => Asset::ACTIVE,
            ]);

            $posted = $this->poster->post(new PostJournal(
                householdId: $householdId,
                entryDate: $asset->acquisition_date->format('Y-m-d'),
                description: 'Perolehan aset: '.$asset->ledgerLabel(),
                transactionType: 'asset_acquisition',
                lines: [
                    new JournalLineData($assetAccount->id, debit: $asset->acquisition_cost, memo: $asset->ledgerLabel()),
                    new JournalLineData($payment->id, credit: $asset->acquisition_cost, memo: 'Pembayaran '.$asset->ledgerLabel()),
                ],
                userId: $userId,
                idempotencyKey: 'asset-acq:'.$asset->id,
                sourceType: 'asset',
                sourceId: $asset->id,
            ));
            $asset->forceFill(['acquisition_transaction_id' => $posted->transactionId, 'acquisition_journal_entry_id' => $posted->journalEntryId])->save();
            $this->transactions->linkAsset($householdId, $posted->transactionId, $asset->id);

            $this->saveOwners($asset, $owners);
            $periods = $this->planner->create($asset);
            $this->auditor->record('assets.asset.acquired', $householdId, 'asset', $asset->id, [
                'name' => $asset->ledgerLabel(), 'cost' => $asset->acquisition_cost, 'category' => $category->key,
                'transaction_id' => $posted->transactionId, 'schedule_periods' => $periods,
            ], $userId);

            return [$asset, true];
        });
    }

    /**
     * "Register as Asset" (PRD §14.1): membuat aset dari transaksi pembelian yang SUDAH diposting. Tidak memposting jurnal
     * baru (jurnal pembelian sudah ada dan debitnya sudah ke akun aset, bukan beban); hanya menautkan transaksi, membentuk
     * aset dan jadwal penyusutan dalam satu transaksi database.
     *
     * @param  array<string, mixed>  $data  category_id wajib; sisanya opsional (kondisi, umur, residu, pemilik, dsb.)
     *
     * @throws DomainRuleViolation
     */
    public function registerFromTransaction(string $householdId, string $userId, string $transactionId, array $data): Asset
    {
        $household = $this->household($householdId);
        $view = $this->transactions->find($householdId, $transactionId)
            ?? throw new DomainRuleViolation('Transaksi tidak ditemukan pada rumah tangga ini.', 'transaction_id');
        if ($view->status !== 'posted') {
            throw new DomainRuleViolation('Hanya transaksi yang sudah diposting yang dapat didaftarkan sebagai aset.', 'transaction_id');
        }
        if ($view->type !== 'purchase') {
            throw new DomainRuleViolation('Hanya transaksi bertipe Pembelian ke akun aset yang dapat didaftarkan sebagai aset (pengeluaran/beban biasa tidak dapat).', 'transaction_id');
        }
        if ($view->toAccountId === null) {
            throw new DomainRuleViolation('Transaksi ini tidak memiliki akun aset tujuan.', 'transaction_id');
        }
        $account = $this->accounts->find($householdId, $view->toAccountId);
        if ($account === null || $account->type !== 'asset' || $account->isCash || $account->isContra) {
            throw new DomainRuleViolation('Akun tujuan pembelian harus akun aset (bukan kas/bank) agar dapat didaftarkan sebagai aset.', 'transaction_id');
        }
        if (trim($view->currency) !== $household->baseCurrency) {
            throw new DomainRuleViolation('Mata uang transaksi berbeda dengan mata uang rumah tangga.', 'transaction_id');
        }
        $category = $this->category($householdId, (string) ($data['category_id'] ?? ''));
        $cost = Money::parsePositive($view->amount, 'acquisition_cost');
        $attrs = $this->attributes($householdId, $household, $category, ['name' => ($data['name'] ?? '') !== '' ? $data['name'] : mb_substr($view->description, 0, 150), 'acquisition_date' => $view->date] + $data, $cost, $view->date);
        $owners = $this->owners($householdId, $data['owners'] ?? [], $attrs['classification']);

        return DB::transaction(function () use ($householdId, $userId, $view, $account, $category, $attrs, $owners) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['asset-register:'.$view->id]);
            if ($view->assetId !== null || Asset::query()->where('acquisition_transaction_id', $view->id)->exists()) {
                throw new DomainRuleViolation('Transaksi ini sudah terdaftar sebagai aset.', 'transaction_id');
            }

            $special = $this->assetAccounts->ensure($householdId);
            $asset = Asset::query()->create($attrs + [
                'household_id' => $householdId, 'category_id' => $category->id, 'asset_account_id' => $account->id,
                'accumulated_account_id' => $special['accumulated']->id, 'expense_account_id' => $special['expense']->id,
                'acquisition_transaction_id' => $view->id, 'acquisition_journal_entry_id' => $view->journalEntryId,
                'created_by' => $userId, 'status' => Asset::ACTIVE,
            ]);
            $this->transactions->linkAsset($householdId, $view->id, $asset->id);
            $this->saveOwners($asset, $owners);
            $periods = $this->planner->create($asset);
            $this->auditor->record('assets.asset.registered', $householdId, 'asset', $asset->id, [
                'name' => $asset->ledgerLabel(), 'cost' => $asset->acquisition_cost, 'transaction_id' => $view->id, 'schedule_periods' => $periods,
            ], $userId);

            return $asset;
        });
    }

    /**
     * Ubah data deskriptif (bukan parameter keuangan). Klasifikasi private mensyaratkan pemilik.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(string $householdId, string $userId, string $assetId, array $data): Asset
    {
        return DB::transaction(function () use ($householdId, $userId, $assetId, $data) {
            $asset = Asset::query()->where('household_id', $householdId)->whereKey($assetId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Aset tidak ditemukan.');
            $changes = [];
            if (array_key_exists('name', $data)) {
                $changes['name'] = $this->text($data['name'], 150, 'name', required: true);
            }
            foreach (['description' => 5000, 'serial_number' => 100, 'location' => 150, 'notes' => 5000] as $field => $max) {
                if (array_key_exists($field, $data)) {
                    $changes[$field] = $this->text($data[$field], $max, $field);
                }
            }
            if (array_key_exists('condition', $data)) {
                $changes['condition'] = (AssetCondition::tryFrom((string) $data['condition']) ?? throw new DomainRuleViolation('Kondisi tidak valid.', 'condition'))->value;
            }
            if (array_key_exists('warranty_until', $data)) {
                $changes['warranty_until'] = ($data['warranty_until'] === null || $data['warranty_until'] === '') ? null : $this->date($data['warranty_until'], 'warranty_until');
            }
            if (array_key_exists('classification', $data)) {
                $classification = (string) $data['classification'];
                if (! in_array($classification, ['shared', 'private'], true)) {
                    throw new DomainRuleViolation('Klasifikasi harus shared atau private.', 'classification');
                }
                if ($classification === 'private' && ! AssetOwner::query()->where('asset_id', $asset->id)->exists()) {
                    throw new DomainRuleViolation('Aset privat harus memiliki pemilik; atur kepemilikan terlebih dahulu.', 'classification');
                }
                $changes['classification'] = $classification;
            }
            if ($changes === []) {
                return $asset;
            }
            $asset->forceFill($changes)->save();
            $this->auditor->record('assets.asset.updated', $householdId, 'asset', $asset->id, ['fields' => array_keys($changes)], $userId);

            return $asset;
        });
    }

    /**
     * Ganti daftar pemilik. Kosong = milik bersama rumah tangga (tidak boleh untuk aset privat).
     *
     * @param  list<array{person_id: string, percent: mixed}>  $owners
     */
    public function replaceOwners(string $householdId, string $userId, string $assetId, array $owners): Asset
    {
        return DB::transaction(function () use ($householdId, $userId, $assetId, $owners) {
            $asset = Asset::query()->where('household_id', $householdId)->whereKey($assetId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Aset tidak ditemukan.');
            $normalized = $this->owners($householdId, $owners, $asset->classification);
            $this->saveOwners($asset, $normalized);
            $this->auditor->record('assets.asset.owners_changed', $householdId, 'asset', $asset->id, [
                'owners' => array_map(fn (array $o) => ['person_id' => $o['person_id'], 'percent' => $o['percent']], $normalized),
            ], $userId);

            return $asset;
        });
    }

    /**
     * Revisi estimasi penyusutan (umur manfaat total, residu, metode) secara PROSPEKTIF: baris yang sudah diposting tidak
     * diubah; sisa jadwal dihitung ulang dari nilai buku saat ini. Perubahan dicatat di audit dengan nilai lama dan baru.
     *
     * @param  array<string, mixed>  $data  useful_life_months, salvage_value, depreciation_method?, declining_factor?
     */
    public function reviseDepreciation(string $householdId, string $userId, string $assetId, array $data): Asset
    {
        return DB::transaction(function () use ($householdId, $userId, $assetId, $data) {
            $asset = Asset::query()->where('household_id', $householdId)->whereKey($assetId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Aset tidak ditemukan.');
            if (! $asset->isActive() || ! $asset->is_depreciable) {
                throw new DomainRuleViolation('Hanya aset aktif yang disusutkan yang dapat direvisi.');
            }
            $life = (int) ($data['useful_life_months'] ?? $asset->useful_life_months);
            $salvage = isset($data['salvage_value']) && $data['salvage_value'] !== '' ? Money::parse($data['salvage_value'], 'salvage_value') : $asset->salvage_value;
            $method = DepreciationMethod::tryFrom((string) ($data['depreciation_method'] ?? $asset->depreciation_method))
                ?? throw new DomainRuleViolation('Metode penyusutan tidak dikenal.', 'depreciation_method');
            $factor = $method === DepreciationMethod::DecliningBalance ? (string) ($data['declining_factor'] ?? $asset->declining_factor ?? '1.5') : null;

            $posted = DepreciationSchedule::query()->where('asset_id', $asset->id)->where('status', DepreciationSchedule::POSTED);
            $accumulated = (string) (clone $posted)->sum('amount');
            $accumulated = Decimal::normalize($accumulated === '' ? '0' : $accumulated);
            $lastPosted = (clone $posted)->orderByDesc('period_no')->first();
            $postedCount = (int) (clone $posted)->max('period_no');
            $bookValue = Decimal::sub($asset->acquisition_cost, $accumulated);
            if (Decimal::cmp($salvage, $bookValue) > 0) {
                throw new DomainRuleViolation('Nilai residu baru tidak boleh melebihi nilai buku saat ini ('.$bookValue.').', 'salvage_value');
            }
            $remaining = $life - $postedCount;
            if ($remaining < 1) {
                throw new DomainRuleViolation("Umur manfaat baru harus lebih dari {$postedCount} bulan (periode yang sudah diposting).", 'useful_life_months');
            }
            $start = $lastPosted === null
                ? $asset->depreciation_start->format('Y-m-d')
                : $lastPosted->period_end->modify('first day of next month')->format('Y-m-d');
            $periods = DepreciationScheduler::generate($bookValue, $salvage, $remaining, $start, $method, $factor);

            DepreciationSchedule::query()->where('asset_id', $asset->id)->where('status', DepreciationSchedule::SCHEDULED)->delete();
            $now = now();
            $rows = [];
            foreach ($periods as $p) {
                $rows[] = [
                    'id' => (string) Str::uuid7(), 'asset_id' => $asset->id, 'household_id' => $householdId, 'period_no' => $postedCount + $p->number,
                    'period_start' => $p->periodStart, 'period_end' => $p->periodEnd, 'amount' => $p->amount,
                    'accumulated' => Decimal::add($accumulated, $p->accumulated), 'book_value_after' => $p->bookValueAfter,
                    'status' => DepreciationSchedule::SCHEDULED, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            DB::table('depreciation_schedules')->insert($rows);

            $old = ['useful_life_months' => $asset->useful_life_months, 'salvage_value' => $asset->salvage_value, 'depreciation_method' => $asset->depreciation_method, 'declining_factor' => $asset->declining_factor];
            $asset->forceFill(['useful_life_months' => $life, 'salvage_value' => $salvage, 'depreciation_method' => $method->value, 'declining_factor' => $factor])->save();
            $this->auditor->record('assets.asset.depreciation_revised', $householdId, 'asset', $asset->id, [
                'old' => $old, 'new' => ['useful_life_months' => $life, 'salvage_value' => $salvage, 'depreciation_method' => $method->value, 'declining_factor' => $factor],
                'book_value_at_revision' => $bookValue,
            ], $userId);

            return $asset;
        });
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function household(string $householdId): HouseholdView
    {
        return $this->households->findHousehold($householdId) ?? throw new DomainRuleViolation('Rumah tangga tidak ditemukan.');
    }

    private function category(string $householdId, string $categoryId): AssetCategory
    {
        return $this->categories->findUsable($householdId, $categoryId)
            ?? throw new DomainRuleViolation('Kategori aset tidak valid.', 'category_id');
    }

    private function assetAccount(string $householdId, AssetCategory $category, mixed $accountId): AccountView
    {
        if ($accountId === null || $accountId === '') {
            return $this->assetAccounts->assetAccountFor($householdId, $category->default_asset_account_code);
        }
        $account = $this->accounts->find($householdId, (string) $accountId);
        if ($account === null || $account->type !== 'asset' || ! $account->isPostable || $account->isCash || $account->isContra) {
            throw new DomainRuleViolation('Akun aset harus akun aset non-kas yang dapat diposting pada rumah tangga ini.', 'asset_account_id');
        }

        return $account;
    }

    /**
     * Atribut kolom aset (tanpa akun/pembuat) dari masukan, dengan bawaan dari kategori.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(string $householdId, HouseholdView $household, AssetCategory $category, array $data, string $cost, string $acquisitionDate): array
    {
        $depreciable = isset($data['is_depreciable']) && $data['is_depreciable'] !== '' ? filter_var($data['is_depreciable'], FILTER_VALIDATE_BOOLEAN) : $category->is_depreciable;
        $method = DepreciationMethod::tryFrom((string) (($data['depreciation_method'] ?? '') !== '' ? $data['depreciation_method'] : $category->default_method))
            ?? throw new DomainRuleViolation('Metode penyusutan tidak dikenal.', 'depreciation_method');
        $life = ($data['useful_life_months'] ?? '') !== '' ? (int) $data['useful_life_months'] : $category->default_useful_life_months;
        if ($depreciable && ($life < 1 || $life > 1200)) {
            throw new DomainRuleViolation('Umur manfaat wajib diisi antara 1 dan 1200 bulan untuk aset yang disusutkan.', 'useful_life_months');
        }
        if (($data['salvage_value'] ?? '') !== '') {
            $salvage = Money::parse($data['salvage_value'], 'salvage_value');
        } else {
            $salvage = $depreciable ? Decimal::mul($cost, Decimal::div($category->salvage_percent, '100', 8)) : '0.0000';
        }
        if (Decimal::cmp($salvage, $cost) > 0) {
            throw new DomainRuleViolation('Nilai residu tidak boleh melebihi biaya perolehan.', 'salvage_value');
        }
        $start = ($data['depreciation_start'] ?? '') !== '' ? $this->date($data['depreciation_start'], 'depreciation_start') : $acquisitionDate;
        if ($start < $acquisitionDate) {
            throw new DomainRuleViolation('Tanggal mulai penyusutan tidak boleh sebelum tanggal perolehan.', 'depreciation_start');
        }
        $factor = null;
        if ($method === DepreciationMethod::DecliningBalance) {
            $factor = (string) (($data['declining_factor'] ?? '') !== '' ? $data['declining_factor'] : '1.5');
            if (preg_match('/^\d{1,2}(\.\d{1,3})?$/', $factor) !== 1 || bccomp($factor, '0', 3) <= 0 || bccomp($factor, '5', 3) > 0) {
                throw new DomainRuleViolation('Faktor saldo menurun harus lebih dari 0 dan paling banyak 5.', 'declining_factor');
            }
        }
        $condition = AssetCondition::tryFrom((string) (($data['condition'] ?? '') !== '' ? $data['condition'] : 'good'))
            ?? throw new DomainRuleViolation('Kondisi tidak valid.', 'condition');
        $classification = (string) (($data['classification'] ?? '') !== '' ? $data['classification'] : 'shared');
        if (! in_array($classification, ['shared', 'private'], true)) {
            throw new DomainRuleViolation('Klasifikasi harus shared atau private.', 'classification');
        }

        return [
            'name' => $this->text($data['name'] ?? null, 150, 'name', required: true),
            'description' => $this->text($data['description'] ?? null, 5000, 'description'),
            'serial_number' => $this->text($data['serial_number'] ?? null, 100, 'serial_number'),
            'location' => $this->text($data['location'] ?? null, 150, 'location'),
            'notes' => $this->text($data['notes'] ?? null, 5000, 'notes'),
            'condition' => $condition->value,
            'warranty_until' => ($data['warranty_until'] ?? '') !== '' ? $this->date($data['warranty_until'], 'warranty_until') : null,
            'acquisition_date' => $acquisitionDate,
            'acquisition_cost' => $cost,
            'currency' => $household->baseCurrency,
            'salvage_value' => $salvage,
            'is_depreciable' => $depreciable,
            'useful_life_months' => $depreciable ? $life : 0,
            'depreciation_method' => $method->value,
            'declining_factor' => $factor,
            'depreciation_start' => $start,
            'classification' => $classification,
        ];
    }

    /**
     * @param  mixed  $owners  daftar [person_id, percent]
     * @return list<array{person_id: string, percent: string}>
     */
    private function owners(string $householdId, mixed $owners, string $classification): array
    {
        $normalized = OwnershipRules::normalize(is_array($owners) ? array_values($owners) : []);
        foreach ($normalized as $i => $owner) {
            if (! $this->memberships->isActiveMemberPerson($owner['person_id'], $householdId)) {
                throw new DomainRuleViolation('Pemilik harus anggota aktif rumah tangga ini.', "owners.{$i}.person_id");
            }
        }
        if ($classification === 'private' && $normalized === []) {
            throw new DomainRuleViolation('Aset privat harus memiliki pemilik.', 'owners');
        }

        return $normalized;
    }

    /** @param  list<array{person_id: string, percent: string}>  $owners */
    private function saveOwners(Asset $asset, array $owners): void
    {
        AssetOwner::query()->where('asset_id', $asset->id)->delete();
        foreach ($owners as $owner) {
            AssetOwner::query()->create(['asset_id' => $asset->id, 'person_id' => $owner['person_id'], 'ownership_percent' => $owner['percent']]);
        }
    }

    private function text(mixed $value, int $max, string $field, bool $required = false): ?string
    {
        $text = $value === null ? '' : trim((string) $value);
        if ($text === '') {
            if ($required) {
                throw new DomainRuleViolation('Kolom ini wajib diisi.', $field);
            }

            return null;
        }
        if (mb_strlen($text) > $max) {
            throw new DomainRuleViolation("Maksimal {$max} karakter.", $field);
        }

        return $text;
    }

    private function date(mixed $value, string $field): string
    {
        $text = is_string($value) ? $value : '';
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if ($d === false || $d->format('Y-m-d') !== $text) {
            throw new DomainRuleViolation('Tanggal harus berformat Y-m-d.', $field);
        }

        return $text;
    }
}
