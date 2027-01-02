<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingMarginObservation;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingMarginSourceEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;
use Kanvas\Souk\Shipping\Tiers\Notifications\ShippingMarginAlertNotification;

class SendShippingMarginAlertAction
{
    public function __construct(
        protected ShippingTierOffer $offer,
        protected ShippingMarginSourceEnum $source,
        protected ShippingMarginObservation $observation,
        protected ?string $alternativeService = null,
    ) {
    }

    public function execute(): void
    {
        $this->offer->company->user?->notify(new ShippingMarginAlertNotification(
            offer: $this->offer,
            source: $this->source,
            observation: $this->observation,
            alternativeService: $this->alternativeService,
        ));
    }
}
