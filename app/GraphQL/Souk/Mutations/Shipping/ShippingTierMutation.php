<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Mutations\Shipping;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Souk\Shipping\Tiers\Actions\AcceptShippingTierOfferMarginRiskAction;
use Kanvas\Souk\Shipping\Tiers\Actions\CreateShippingTierAction;
use Kanvas\Souk\Shipping\Tiers\Actions\CreateShippingTierOfferAction;
use Kanvas\Souk\Shipping\Tiers\Actions\DeleteShippingTierAction;
use Kanvas\Souk\Shipping\Tiers\Actions\DeleteShippingTierOfferAction;
use Kanvas\Souk\Shipping\Tiers\Actions\UpdateShippingTierAction;
use Kanvas\Souk\Shipping\Tiers\Actions\UpdateShippingTierOfferAction;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTier as ShippingTierData;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOffer as ShippingTierOfferData;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class ShippingTierMutation
{
    use ResolvesActingContext;

    public function create(mixed $rootValue, array $request): ShippingTier
    {
        $ctx = $this->actingContext();

        return new CreateShippingTierAction(
            ShippingTierData::from(
                $ctx->app,
                $ctx->user,
                $ctx->company,
                $request['input'],
            ),
        )->execute();
    }

    public function update(mixed $rootValue, array $request): ShippingTier
    {
        $ctx = $this->actingContext();

        $tier = ShippingTier::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new UpdateShippingTierAction(
            $tier,
            ShippingTierData::forUpdate(
                $tier,
                $ctx->app,
                $ctx->company,
                $ctx->user,
                $request['input'],
            ),
        )->execute();
    }

    public function delete(mixed $rootValue, array $request): bool
    {
        $ctx = $this->actingContext();

        $tier = ShippingTier::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new DeleteShippingTierAction($tier)->execute();
    }

    public function createOffer(mixed $rootValue, array $request): ShippingTierOffer
    {
        $ctx = $this->actingContext();

        return new CreateShippingTierOfferAction(
            ShippingTierOfferData::from(
                $ctx->app,
                $ctx->user,
                $ctx->company,
                $request['input'],
            ),
        )->execute();
    }

    public function updateOffer(mixed $rootValue, array $request): ShippingTierOffer
    {
        $ctx = $this->actingContext();

        $offer = ShippingTierOffer::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new UpdateShippingTierOfferAction(
            $offer,
            ShippingTierOfferData::forUpdate(
                $offer,
                $ctx->app,
                $ctx->company,
                $ctx->user,
                $request['input'],
            ),
        )->execute();
    }

    public function acceptOfferMarginRisk(mixed $rootValue, array $request): ShippingTierOffer
    {
        $ctx = $this->actingContext();

        $offer = ShippingTierOffer::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new AcceptShippingTierOfferMarginRiskAction($offer)->execute();
    }

    public function deleteOffer(mixed $rootValue, array $request): bool
    {
        $ctx = $this->actingContext();

        $offer = ShippingTierOffer::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new DeleteShippingTierOfferAction($offer)->execute();
    }
}
