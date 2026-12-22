<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Baka\Contracts\CompanyInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\DataTransferObject\ShipmentRequest;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingQuote;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\FreeShipping\Actions\ApplyFreeShippingRuleAction;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierQuote;
use Wearepixel\Cart\Cart;

class ApplyFreeShippingToTierQuotesAction
{
    public function __construct(
        protected Apps $app,
        protected CompanyInterface $company,
        protected Regions $region,
        protected Cart $cart,
        protected ShippingDestination $destination,
        protected ShipmentRequest $request,
        protected array $tierQuotes,
    ) {
    }

    public function execute(): array
    {
        if ($this->tierQuotes === []) {
            return [];
        }

        $priced = array_map(
            fn (ShippingTierQuote $tierQuote): ShippingQuote => $this->priceQuote($tierQuote),
            $this->tierQuotes
        );

        $rewritten = new ApplyFreeShippingRuleAction(
            app: $this->app,
            cart: $this->cart,
            company: $this->company,
            region: $this->region,
            destination: $this->destination,
            request: $this->request,
            quotes: $priced,
        )->execute();

        $byTier = [];

        foreach ($rewritten as $quote) {
            $byTier[$quote->meta[ShippingConditionEnum::TIER->value]] = $quote;
        }

        return array_map(
            fn (ShippingTierQuote $tierQuote): ShippingTierQuote => $this->withRewrite(
                $tierQuote,
                $byTier[$tierQuote->tier->code]
            ),
            $this->tierQuotes
        );
    }

    private function priceQuote(ShippingTierQuote $tierQuote): ShippingQuote
    {
        $quote = $tierQuote->quote;

        return new ShippingQuote(
            provider: $quote->provider,
            serviceCode: $quote->serviceCode,
            serviceName: $quote->serviceName,
            amount: $tierQuote->customerAmount,
            currency: $quote->currency,
            transitMinDays: $quote->transitMinDays,
            transitMaxDays: $quote->transitMaxDays,
            meta: [ShippingConditionEnum::TIER->value => $tierQuote->tier->code],
            bookingMeta: $quote->bookingMeta,
        );
    }

    private function withRewrite(ShippingTierQuote $tierQuote, ShippingQuote $rewritten): ShippingTierQuote
    {
        if (! isset($rewritten->meta[ShippingConditionEnum::FREE_SHIPPING_REASON->value])) {
            return $tierQuote;
        }

        return $tierQuote->withFreeShipping($rewritten->amount, $rewritten->meta);
    }
}
