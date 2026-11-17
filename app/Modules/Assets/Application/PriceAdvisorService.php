<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Assets\Domain\AssetCondition;
use App\Modules\Assets\Domain\Money;
use App\Modules\Assets\Domain\PricingPolicy;
use App\Modules\Assets\Domain\SellingPriceAdvice;
use App\Modules\Assets\Domain\SellingPriceAdvisor;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetCategory;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;

/** Menghimpun data aset (jadwal, valuasi terakhir, parameter kategori, pemeliharaan) untuk asisten harga jual minimum. */
final class PriceAdvisorService
{
    public function __construct(
        private readonly DepreciationPlanner $planner,
        private readonly ValuationService $valuations,
        private readonly MaintenanceService $maintenance,
        private readonly HouseholdDirectory $households,
    ) {}

    /**
     * @param  array<string, mixed>  $params  policy, custom_target, selling_fee_percent, fixed_selling_costs, negotiation_margin_percent, as_of, price
     * @return array{advice: SellingPriceAdvice, as_of: string, price: ?string, gain_loss_at_price: ?string}
     *
     * @throws DomainRuleViolation
     */
    public function advise(Asset $asset, array $params = []): array
    {
        if (! $asset->isActive()) {
            throw new DomainRuleViolation('Aset ini sudah dilepas; asisten harga hanya untuk aset aktif.');
        }
        $policy = PricingPolicy::tryFrom((string) (($params['policy'] ?? '') !== '' ? $params['policy'] : 'book_value'))
            ?? throw new DomainRuleViolation('Kebijakan harga tidak dikenal.', 'policy');
        $asOf = ($params['as_of'] ?? '') !== '' ? (string) $params['as_of'] : $this->today($asset->household_id);
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $asOf);
        if ($d === false || $d->format('Y-m-d') !== $asOf) {
            throw new DomainRuleViolation('Tanggal acuan harus berformat Y-m-d.', 'as_of');
        }

        $latest = $this->valuations->latestMarket($asset->id, $asOf);
        $custom = ($params['custom_target'] ?? '') !== '' ? Money::parse($params['custom_target'], 'custom_target') : null;
        $price = ($params['price'] ?? '') !== '' ? Money::parse($params['price'], 'price') : null;

        $advice = SellingPriceAdvisor::advise(
            acquisitionCost: $asset->acquisition_cost,
            acquisitionDate: $asset->acquisition_date->format('Y-m-d'),
            schedule: $this->planner->periods($asset->id),
            asOf: $asOf,
            annualMarketDecayPercent: (string) (AssetCategory::query()->whereKey($asset->category_id)->value('market_decay_percent') ?? '0'),
            conditionFactor: (AssetCondition::tryFrom($asset->condition) ?? AssetCondition::Good)->factor(),
            latestMarketAmount: $latest?->amount,
            latestMarketDate: $latest?->valued_on->format('Y-m-d'),
            policy: $policy,
            customTarget: $custom,
            sellingFeePercent: Money::percent(($params['selling_fee_percent'] ?? '') === '' ? '0' : $params['selling_fee_percent'], 'selling_fee_percent'),
            fixedSellingCosts: Money::parse(($params['fixed_selling_costs'] ?? '') === '' ? '0' : $params['fixed_selling_costs'], 'fixed_selling_costs'),
            negotiationMarginPercent: Money::percent(($params['negotiation_margin_percent'] ?? '') === '' ? '0' : $params['negotiation_margin_percent'], 'negotiation_margin_percent'),
            maintenanceTotal: $this->maintenance->totalCost($asset->id),
        );

        return ['advice' => $advice, 'as_of' => $asOf, 'price' => $price, 'gain_loss_at_price' => $price === null ? null : $advice->gainLossAt($price)];
    }

    private function today(string $householdId): string
    {
        $tz = $this->households->findHousehold($householdId)->timezone ?? 'UTC';

        return CarbonImmutable::now($tz)->format('Y-m-d');
    }
}
