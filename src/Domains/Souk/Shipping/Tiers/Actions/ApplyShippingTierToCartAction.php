<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\ScrapperApi\Enums\ShippingCostEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierQuote;
use Wearepixel\Cart\Cart;
use Wearepixel\Cart\CartCondition;

class ApplyShippingTierToCartAction
{
    public const UNAVAILABLE_MESSAGE = 'Shipping tier not available';

    public function __construct(
        protected Apps $app,
        protected CompanyInterface $company,
        protected Regions $region,
        protected Cart $cart,
        protected string $tier,
        protected ShippingDestination $destination,
        protected string $unavailableMessage = self::UNAVAILABLE_MESSAGE,
        protected bool $fallBackToCheapest = false,
    ) {
    }

    public function execute(): CartCondition
    {
        if ($this->app->get(ShippingCostEnum::LOCOMPRO_COST->value)) {
            throw new ValidationException('Provider shipping quotes are not available for this app');
        }

        $tierQuote = $this->findTierQuote();

        $this->cart->removeCartCondition(ShippingConditionEnum::NAME->value);
        $condition = $this->buildCondition($tierQuote);
        $this->cart->condition($condition);

        return $condition;
    }

    private function findTierQuote(): ShippingTierQuote
    {
        $tierQuotes = new GetCartShippingTierQuotesAction(
            app: $this->app,
            company: $this->company,
            region: $this->region,
            cart: $this->cart,
            destination: $this->destination,
        )->execute();

        foreach ($tierQuotes as $tierQuote) {
            if ($tierQuote->tier->code === $this->tier) {
                return $tierQuote;
            }
        }

        if ($this->fallBackToCheapest && $tierQuotes !== []) {
            usort(
                $tierQuotes,
                fn (ShippingTierQuote $a, ShippingTierQuote $b): int => $a->customerAmount <=> $b->customerAmount
            );

            return $tierQuotes[0];
        }

        throw new ValidationException($this->unavailableMessage);
    }

    private function buildCondition(ShippingTierQuote $tierQuote): CartCondition
    {
        $quote = $tierQuote->quote;

        return new CartCondition([
            'name' => ShippingConditionEnum::NAME->value,
            'type' => ShippingConditionEnum::TYPE->value,
            'target' => ShippingConditionEnum::TARGET->value,
            'value' => '+' . $tierQuote->customerAmount,
            'attributes' => [
                ...$tierQuote->freeShipping,
                ShippingConditionEnum::TIER->value => $tierQuote->tier->code,
                ShippingConditionEnum::TIER_NAME->value => $tierQuote->tier->name,
                ShippingConditionEnum::TIER_OFFER_ID->value => $tierQuote->offer->getId(),
                ShippingConditionEnum::PROVIDER->value => $quote->provider,
                ShippingConditionEnum::SERVICE->value => $quote->serviceCode,
                ShippingConditionEnum::SERVICE_NAME->value => $quote->serviceName,
                ShippingConditionEnum::METHOD_NAME->value => $tierQuote->tier->name,
                ShippingConditionEnum::ESTIMATE_SHIPPING_DATE->value => $quote->estimatedShippingDate(),
                ShippingConditionEnum::DESTINATION->value => $this->destination->toInput(),
                ShippingConditionEnum::QUOTED_AMOUNT->value => $tierQuote->carrierAmount(),
                ShippingConditionEnum::CARRIER_AMOUNT->value => $tierQuote->carrierAmount(),
                ShippingConditionEnum::CURRENCY->value => $tierQuote->currency(),
                ShippingConditionEnum::QUOTED_AT->value => Carbon::now()->toIso8601String(),
                ...($quote->bookingMeta === []
                    ? []
                    : [ShippingConditionEnum::BOOKING_META->value => $quote->bookingMeta]),
            ],
        ]);
    }
}
