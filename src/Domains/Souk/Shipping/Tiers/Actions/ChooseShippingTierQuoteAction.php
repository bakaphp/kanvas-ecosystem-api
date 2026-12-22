<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierChoice;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierPricing;

class ChooseShippingTierQuoteAction
{
    public function __construct(
        protected array $quotes,
        protected array $services,
        protected ShippingTierPricing $pricing,
    ) {
    }

    public function execute(): ?ShippingTierChoice
    {
        $allowed = array_map('strtolower', $this->services);
        $candidates = array_values(array_filter(
            $this->quotes,
            fn (ShippingQuote $quote): bool => $quote->provider !== ShippingQuote::FREE
                && in_array(ShippingServiceKey::ofQuote($quote), $allowed, true)
        ));

        usort($candidates, fn (ShippingQuote $a, ShippingQuote $b): int => $a->amount <=> $b->amount);

        foreach ($candidates as $quote) {
            $customerAmount = $this->pricing->customerAmount($quote->amount, $quote->currency);

            if ($customerAmount !== null) {
                return new ShippingTierChoice($quote, $customerAmount);
            }
        }

        return null;
    }
}
