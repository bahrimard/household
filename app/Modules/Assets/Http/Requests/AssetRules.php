<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Requests;

use App\Modules\Assets\Domain\AssetCondition;
use App\Modules\Assets\Domain\DepreciationMethod;

/** Aturan validasi bentuk masukan (format/panjang); aturan bisnis ditegakkan di AssetService dan Domain. */
final class AssetRules
{
    /** Uang: angka desimal tidak negatif (string atau angka JSON), maksimal 16 digit dan 4 desimal. */
    public const MONEY = 'regex:/^\d{1,16}(\.\d{1,4})?$/';

    public const PERCENT = 'regex:/^\d{1,3}(\.\d{1,4})?$/';

    /** @return array<string, list<string>> */
    public static function acquisition(): array
    {
        return self::common() + [
            'acquisition_date' => ['required', 'date_format:Y-m-d'],
            'acquisition_cost' => ['required', self::MONEY],
            'payment_account_id' => ['required', 'uuid'],
            'asset_account_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, list<string>> */
    public static function registration(): array
    {
        // Nama opsional: bawaan diambil dari deskripsi transaksi.
        return ['transaction_id' => ['required', 'uuid'], 'name' => ['nullable', 'string', 'max:150']] + self::common();
    }

    /** @return array<string, list<string>> */
    public static function details(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'serial_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'location' => ['sometimes', 'nullable', 'string', 'max:150'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'condition' => ['sometimes', 'in:'.implode(',', array_keys(AssetCondition::options()))],
            'warranty_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'classification' => ['sometimes', 'in:shared,private'],
        ];
    }

    /** @return array<string, list<string>> */
    public static function disposal(): array
    {
        return [
            'disposed_on' => ['required', 'date_format:Y-m-d'],
            'proceeds' => ['nullable', self::MONEY],
            'selling_costs' => ['nullable', self::MONEY],
            'proceeds_account_id' => ['nullable', 'uuid'],
            'disposal_type' => ['nullable', 'in:sold,disposed,written_off'],
            'counterparty' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, list<string>> */
    public static function valuation(): array
    {
        return [
            'valued_on' => ['required', 'date_format:Y-m-d'],
            'type' => ['required', 'in:book,market,appraisal'],
            'amount' => ['required', self::MONEY],
            'source' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, list<string>> */
    public static function maintenance(): array
    {
        return [
            'performed_on' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:500'],
            'cost' => ['nullable', self::MONEY],
            'vendor' => ['nullable', 'string', 'max:150'],
            'next_due_on' => ['nullable', 'date_format:Y-m-d'],
            'transaction_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, list<string>> */
    public static function advisor(): array
    {
        return [
            'policy' => ['nullable', 'in:book_value,acquisition_cost,ownership_cost,market_value,custom'],
            'custom_target' => ['nullable', self::MONEY],
            'selling_fee_percent' => ['nullable', self::PERCENT],
            'fixed_selling_costs' => ['nullable', self::MONEY],
            'negotiation_margin_percent' => ['nullable', self::PERCENT],
            'as_of' => ['nullable', 'date_format:Y-m-d'],
            'price' => ['nullable', self::MONEY],
        ];
    }

    /** @return array<string, list<string>> */
    private static function common(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'category_id' => ['required', 'uuid'],
            'description' => ['nullable', 'string', 'max:5000'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable', 'string', 'max:150'],
            'condition' => ['nullable', 'in:'.implode(',', array_keys(AssetCondition::options()))],
            'warranty_until' => ['nullable', 'date_format:Y-m-d'],
            'salvage_value' => ['nullable', self::MONEY],
            'is_depreciable' => ['nullable', 'boolean'],
            'useful_life_months' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'depreciation_method' => ['nullable', 'in:'.implode(',', DepreciationMethod::values())],
            'declining_factor' => ['nullable', 'numeric', 'gt:0', 'max:5'],
            'depreciation_start' => ['nullable', 'date_format:Y-m-d'],
            'classification' => ['nullable', 'in:shared,private'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'owners' => ['nullable', 'array', 'max:20'],
            'owners.*.person_id' => ['required_with:owners', 'uuid'],
            'owners.*.percent' => ['required_with:owners', self::PERCENT],
            'owner_percent' => ['nullable', 'array', 'max:50'],
            'owner_percent.*' => ['nullable', 'string', 'max:10'],
        ];
    }
}
