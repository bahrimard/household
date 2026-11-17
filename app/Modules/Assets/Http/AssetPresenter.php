<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http;

use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetDisposal;
use App\Modules\Assets\Models\AssetOwner;
use App\Modules\Assets\Models\AssetValuation;
use App\Modules\Assets\Models\DepreciationSchedule;

/** Bentuk JSON stabil untuk API aset. Uang selalu string desimal. */
final class AssetPresenter
{
    /** @param  array<string, string|null>|null  $row  baris register (akumulasi/nilai buku) bila tersedia */
    public static function make(Asset $a, bool $detailed = false, ?array $row = null): array
    {
        $data = [
            'id' => $a->id, 'name' => $a->name, 'category_id' => $a->category_id, 'status' => $a->status, 'classification' => $a->classification,
            'serial_number' => $a->serial_number, 'location' => $a->location, 'condition' => $a->condition,
            'acquisition_date' => $a->acquisition_date->format('Y-m-d'), 'acquisition_cost' => $a->acquisition_cost, 'currency' => trim($a->currency),
            'salvage_value' => $a->salvage_value, 'is_depreciable' => $a->is_depreciable, 'useful_life_months' => $a->useful_life_months,
            'depreciation_method' => $a->depreciation_method, 'depreciation_start' => $a->depreciation_start->format('Y-m-d'),
            'acquisition_transaction_id' => $a->acquisition_transaction_id,
        ];
        if ($row !== null) {
            $data['accumulated_depreciation'] = $row['accumulated'];
            $data['book_value'] = $row['book_value'];
        }
        if ($detailed) {
            $data += [
                'description' => $a->description, 'warranty_until' => $a->warranty_until?->format('Y-m-d'), 'notes' => $a->notes,
                'asset_account_id' => $a->asset_account_id, 'accumulated_account_id' => $a->accumulated_account_id, 'expense_account_id' => $a->expense_account_id,
                'owners' => AssetOwner::query()->where('asset_id', $a->id)->orderBy('created_at')->get()->map(fn (AssetOwner $o) => ['person_id' => $o->person_id, 'percent' => $o->ownership_percent])->all(),
                'valuations' => AssetValuation::query()->where('asset_id', $a->id)->orderByDesc('valued_on')->limit(50)->get()
                    ->map(fn (AssetValuation $v) => ['id' => $v->id, 'valued_on' => $v->valued_on->format('Y-m-d'), 'type' => $v->type, 'amount' => $v->amount, 'source' => $v->source])->all(),
                'disposal' => ($d = AssetDisposal::query()->where('asset_id', $a->id)->first()) === null ? null : [
                    'disposed_on' => $d->disposed_on->format('Y-m-d'), 'type' => $d->disposal_type, 'proceeds' => $d->proceeds, 'selling_costs' => $d->selling_costs,
                    'book_value_at_disposal' => $d->book_value_at_disposal, 'gain_loss' => $d->gain_loss, 'journal_entry_id' => $d->journal_entry_id,
                ],
            ];
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public static function scheduleRow(DepreciationSchedule $s): array
    {
        return [
            'period_no' => $s->period_no, 'period_start' => $s->period_start->format('Y-m-d'), 'period_end' => $s->period_end->format('Y-m-d'),
            'amount' => $s->amount, 'accumulated' => $s->accumulated, 'book_value_after' => $s->book_value_after, 'status' => $s->status,
            'journal_entry_id' => $s->journal_entry_id, 'skip_reason' => $s->skip_reason,
        ];
    }
}
