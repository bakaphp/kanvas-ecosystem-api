<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

use Baka\Support\Money;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;

final readonly class ShippingTierOfferPreview
{
    public function __construct(
        public array $quotesByService,
        public string $currency,
        public ?ShippingTierChoice $choice,
    ) {
    }

    public function chosenService(): ?string
    {
        return $this->choice === null ? null : ShippingServiceKey::ofQuote($this->choice->quote);
    }

    public function margin(): ?float
    {
        if ($this->choice === null) {
            return null;
        }

        return Money::cents(Money::of($this->choice->customerAmount)->minus(Money::of($this->choice->quote->amount)));
    }
}
