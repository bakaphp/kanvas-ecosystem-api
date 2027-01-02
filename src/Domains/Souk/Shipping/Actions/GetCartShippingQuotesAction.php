<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Actions;

use Baka\Contracts\CompanyInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Shipping\DataTransferObject\ShippingDestination;
use Kanvas\Souk\Shipping\FreeShipping\Actions\ApplyFreeShippingRuleAction;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Wearepixel\Cart\Cart;

/**
 * Free shipping is applied here, never inside GetShippingQuotesAction: its cache is keyed by a
 * ShipmentRequest with no cart, so a rewrite there would serve one cart's free quote to another.
 */
class GetCartShippingQuotesAction
{
    public const TIERS_ONLY_MESSAGE = 'This store ships by tier, choose a shipping tier';

    public function __construct(
        protected Apps $app,
        protected CompanyInterface $company,
        protected Regions $region,
        protected Cart $cart,
        protected ShippingDestination $destination,
    ) {
    }

    public function execute(): array
    {
        if (ShippingTier::companyShipsByTier($this->app->getId(), $this->company->getId())) {
            throw new ValidationException(self::TIERS_ONLY_MESSAGE);
        }

        $this->destination->assertHasCity();

        $request = new BuildShipmentRequestAction(
            app: $this->app,
            cart: $this->cart,
            destination: $this->destination,
        )->execute();

        if ($request === null) {
            return [];
        }

        $quotes = new GetShippingQuotesAction(
            app: $this->app,
            company: $this->company,
            region: $this->region,
            request: $request,
        )->execute();

        return new ApplyFreeShippingRuleAction(
            app: $this->app,
            cart: $this->cart,
            company: $this->company,
            region: $this->region,
            destination: $this->destination,
            request: $request,
            quotes: $quotes,
        )->execute();
    }
}
