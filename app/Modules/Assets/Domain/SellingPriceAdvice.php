<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

/** Hasil asisten harga jual. Nilai buku, estimasi nilai pasar, dan harga minimum sengaja dipisahkan. */
final readonly class SellingPriceAdvice
{
    /** @param  list<string>  $notes */
    public function __construct(
        public PricingPolicy $policy,
        public string $acquisitionCost,
        public string $accumulatedDepreciation,
        public string $bookValue,
        public string $estimatedMarketValue,
        public string $marketBasis,
        public string $marketReferenceDate,
        public string $targetRecoveryValue,
        public string $recommendedMinimumPrice,
        public string $suggestedListingPrice,
        public string $sellingFeePercent,
        public string $fixedSellingCosts,
        public string $expectedGainLossAtMinimum,
        public array $notes,
    ) {}

    /** Laba/rugi akuntansi bila terjual pada harga tertentu. */
    public function gainLossAt(string $price): string
    {
        return SellingPriceAdvisor::gainLoss($price, $this->sellingFeePercent, $this->fixedSellingCosts, $this->bookValue);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'policy' => $this->policy->value,
            'acquisition_cost' => $this->acquisitionCost,
            'accumulated_depreciation' => $this->accumulatedDepreciation,
            'book_value' => $this->bookValue,
            'estimated_market_value' => $this->estimatedMarketValue,
            'market_basis' => $this->marketBasis,
            'market_reference_date' => $this->marketReferenceDate,
            'target_recovery_value' => $this->targetRecoveryValue,
            'recommended_minimum_price' => $this->recommendedMinimumPrice,
            'suggested_listing_price' => $this->suggestedListingPrice,
            'expected_gain_loss_at_minimum' => $this->expectedGainLossAtMinimum,
            'notes' => $this->notes,
        ];
    }
}
