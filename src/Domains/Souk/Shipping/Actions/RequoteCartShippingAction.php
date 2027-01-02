<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Actions;

use Baka\Contracts\CompanyInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\Tiers\Actions\ApplyShippingTierToCartAction;
use Wearepixel\Cart\Cart;

class RequoteCartShippingAction
{
    public const UNAVAILABLE_MESSAGE = 'Selected shipping service is no longer available';

    public function __construct(
        protected Apps $app,
        protected CompanyInterface $company,
        protected Regions $region,
        protected Cart $cart,
        protected bool $fallBackToCheapest = false,
        protected ?ShippingDestination $destination = null,
    ) {
    }

    public static function providerSelection(Cart $cart): array
    {
        $attributes = $cart->getCondition(ShippingConditionEnum::NAME->value)?->getAttributes() ?? [];

        return empty($attributes[ShippingConditionEnum::PROVIDER->value] ?? null) ? [] : $attributes;
    }

    public function execute(): void
    {
        $attributes = self::providerSelection($this->cart);

        if ($attributes === []) {
            return;
        }

        if ($this->cart->isEmpty()) {
            $this->cart->removeCartCondition(ShippingConditionEnum::NAME->value);

            return;
        }

        if (isset($attributes[ShippingConditionEnum::TIER->value])) {
            $this->requoteTier($attributes);

            return;
        }

        new ApplyShippingQuoteToCartAction(
            app: $this->app,
            company: $this->company,
            region: $this->region,
            cart: $this->cart,
            provider: (string) $attributes[ShippingConditionEnum::PROVIDER->value],
            service: (string) ($attributes[ShippingConditionEnum::SERVICE->value] ?? ''),
            destination: $this->destinationFor($attributes),
            unavailableMessage: self::UNAVAILABLE_MESSAGE,
            fallBackToCheapest: $this->fallBackToCheapest,
        )->execute();
    }

    private function requoteTier(array $attributes): void
    {
        new ApplyShippingTierToCartAction(
            app: $this->app,
            company: $this->company,
            region: $this->region,
            cart: $this->cart,
            tier: (string) $attributes[ShippingConditionEnum::TIER->value],
            destination: $this->destinationFor($attributes),
            unavailableMessage: self::UNAVAILABLE_MESSAGE,
            fallBackToCheapest: $this->fallBackToCheapest,
        )->execute();
    }

    private function destinationFor(array $attributes): ShippingDestination
    {
        return $this->destination
            ?? ShippingDestination::forInput($attributes[ShippingConditionEnum::DESTINATION->value] ?? []);
    }
}
