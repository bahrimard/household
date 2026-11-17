<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Assets\Domain\DepreciationMethod;
use App\Modules\Assets\Domain\Money;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetCategory;
use App\Modules\Audit\Contracts\Auditor;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Kategori aset: bawaan global (household_id NULL) + kategori milik rumah tangga. */
final class CategoryService
{
    public function __construct(private readonly Auditor $auditor) {}

    /** @return Collection<int, AssetCategory> */
    public function listFor(string $householdId, bool $onlyActive = true): Collection
    {
        return AssetCategory::query()
            ->where(fn ($q) => $q->whereNull('household_id')->orWhere('household_id', $householdId))
            ->when($onlyActive, fn ($q) => $q->where('is_active', true))
            ->orderBy('sort_order')->orderBy('name')->get();
    }

    /** Kategori yang boleh dipakai rumah tangga ini (global atau miliknya, aktif). */
    public function findUsable(string $householdId, string $categoryId): ?AssetCategory
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $categoryId) !== 1) {
            return null;
        }

        return AssetCategory::query()->whereKey($categoryId)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('household_id')->orWhere('household_id', $householdId))->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(string $householdId, string $userId, array $data): AssetCategory
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainRuleViolation('Nama kategori wajib diisi (maksimal 100 karakter).', 'name');
        }
        $method = DepreciationMethod::tryFrom((string) ($data['default_method'] ?? 'straight_line'))
            ?? throw new DomainRuleViolation('Metode penyusutan tidak dikenal.', 'default_method');
        $depreciable = filter_var($data['is_depreciable'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $life = (int) ($data['default_useful_life_months'] ?? 0);
        if ($depreciable && ($life < 1 || $life > 1200)) {
            throw new DomainRuleViolation('Umur manfaat bawaan harus antara 1 dan 1200 bulan untuk kategori yang disusutkan.', 'default_useful_life_months');
        }
        $accountCode = (string) ($data['default_asset_account_code'] ?? '1900');
        if (! isset(AssetAccounts::ASSET_ACCOUNTS[$accountCode])) {
            throw new DomainRuleViolation('Akun aset bawaan harus salah satu dari '.implode(', ', array_keys(AssetAccounts::ASSET_ACCOUNTS)).'.', 'default_asset_account_code');
        }

        return DB::transaction(function () use ($householdId, $userId, $name, $method, $depreciable, $life, $accountCode, $data) {
            $key = Str::slug($name, '_') ?: 'kategori';
            $base = $key;
            $i = 2;
            while (AssetCategory::query()->where('key', $key)->where(fn ($q) => $q->where('household_id', $householdId)->orWhereNull('household_id'))->exists()) {
                $key = $base.'_'.$i++;
            }
            $category = AssetCategory::query()->create([
                'household_id' => $householdId, 'key' => mb_substr($key, 0, 40), 'name' => $name,
                'default_useful_life_months' => $depreciable ? $life : 0, 'default_method' => $method->value,
                'salvage_percent' => Money::percent($data['salvage_percent'] ?? '0', 'salvage_percent'),
                'is_depreciable' => $depreciable, 'default_asset_account_code' => $accountCode,
                'market_decay_percent' => Money::percent($data['market_decay_percent'] ?? '0', 'market_decay_percent'),
                'sort_order' => 200, 'is_active' => true,
            ]);
            $this->auditor->record('assets.category.created', $householdId, 'asset_category', $category->id, ['name' => $name], $userId);

            return $category;
        });
    }

    public function toggle(string $householdId, string $userId, string $categoryId): AssetCategory
    {
        $category = AssetCategory::query()->where('household_id', $householdId)->whereKey($categoryId)->first()
            ?? throw new DomainRuleViolation('Kategori tidak ditemukan atau merupakan kategori bawaan.');
        if ($category->is_active && Asset::query()->where('household_id', $householdId)->where('category_id', $category->id)->where('status', Asset::ACTIVE)->exists()) {
            throw new DomainRuleViolation('Kategori masih dipakai aset aktif dan tidak dapat dinonaktifkan.');
        }
        $category->forceFill(['is_active' => ! $category->is_active])->save();
        $this->auditor->record('assets.category.toggled', $householdId, 'asset_category', $category->id, ['is_active' => $category->is_active], $userId);

        return $category;
    }
}
