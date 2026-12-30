<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

use Baka\Support\Money;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

final readonly class ShippingTierQuote
{
    public function __construct(
        public ShippingTier $tier,
        public ShippingTierOffer $offer,
        public ShippingQuote $quote,
        public float $customerAmount,
        public array $freeShipping = [],
    ) {
    }

    public function withFreeShipping(float $customerAmount, array $meta): self
    {
        return new self(
            tier: $this->tier,
            offer: $this->offer,
            quote: $this->quote,
            customerAmount: $customerAmount,
            freeShipping: [
                ...ShippingConditionEnum::freeShippingValues($meta),
                ShippingConditionEnum::CARRIER_AMOUNT->value => $this->carrierAmount(),
            ],
        );
    }

    public function carrierAmount(): float
    {
        return $this->quote->amount;
    }

    public function currency(): string
    {
        return $this->quote->currency;
    }

    public function serviceKey(): string
    {
        return ShippingServiceKey::ofQuote($this->quote);
    }

    public function margin(): float
    {
        return Money::cents(Money::of($this->customerAmount)->minus(Money::of($this->carrierAmount())));
    }
}
