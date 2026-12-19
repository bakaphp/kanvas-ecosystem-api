<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Actions;

use Baka\Users\Contracts\UserInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Connectors\ScrapperApi\Enums\ShippingCostEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Throwable;
use Wearepixel\Cart\Cart;

class RequoteCartShippingForShopperAction
{
    public function __construct(
        protected Apps $app,
        protected Cart $cart,
        protected ?UserInterface $user = null,
        protected ?CompaniesBranches $branch = null,
    ) {
    }

    public function execute(): void
    {
        if ($this->app->get(ShippingCostEnum::LOCOMPRO_COST->value)) {
            return;
        }

        if (RequoteCartShippingAction::providerSelection($this->cart) === []) {
            return;
        }

        $context = new ResolveShippingContextAction(
            app: $this->app,
            user: $this->user,
            branch: $this->branch,
        )->execute();

        if ($context === null) {
            return;
        }

        new RequoteCartShippingAction(
            app: $context->app,
            company: $context->company,
            region: $context->region,
            cart: $this->cart,
            fallBackToCheapest: true,
        )->execute();
    }

    /**
     * A price that could not be confirmed is removed, never kept: the shopper picks shipping again
     * instead of paying a quote that belongs to an earlier cart.
     */
    public function executeOrDropShipping(): void
    {
        try {
            $this->execute();
        } catch (Throwable $exception) {
            if (! $exception instanceof ValidationException) {
                report($exception);
            }

            $this->cart->removeCartCondition(ShippingConditionEnum::NAME->value);
        }
    }
}
