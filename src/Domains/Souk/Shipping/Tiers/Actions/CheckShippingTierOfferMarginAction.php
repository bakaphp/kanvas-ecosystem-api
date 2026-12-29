<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Baka\Support\Money;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingMarginObservation;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingTierOfferPreview;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingMarginSourceEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class CheckShippingTierOfferMarginAction
{
    public function __construct(protected ShippingTierOffer $offer)
    {
    }

    public function execute(): ?bool
    {
        $priced = array_filter(
            new QuoteShippingTierOfferAction($this->offer)->execute(),
            fn (ShippingTierOfferPreview $preview): bool => $preview->choice !== null
        );

        if ($priced === []) {
            return null;
        }

        uasort(
            $priced,
            fn (ShippingTierOfferPreview $a, ShippingTierOfferPreview $b): int => $a->margin() <=> $b->margin()
        );

        $country = (string) array_key_first($priced);
        $preview = $priced[$country];
        $previous = $this->offer->marginState(ShippingMarginSourceEnum::QUOTE);
        $observation = new ShippingMarginObservation(
            margin: $preview->margin(),
            service: (string) $preview->chosenService(),
            carrierAmount: $preview->choice->quote->amount,
            destination: $this->offer->destinationLabel() . ' (' . $country . ')',
            previousMargin: $previous->margin,
            previousService: $previous->service,
            previousCarrierAmount: $previous->carrierAmount,
        );

        $raised = new TrackShippingTierOfferMarginAction(
            offer: $this->offer,
            source: ShippingMarginSourceEnum::QUOTE,
            observation: $observation,
        )->execute();

        if ($raised) {
            new SendShippingMarginAlertAction(
                offer: $this->offer,
                source: ShippingMarginSourceEnum::QUOTE,
                observation: $observation,
                alternativeService: $this->restoringService($preview),
            )->execute();
        }

        return $raised;
    }

    private function restoringService(ShippingTierOfferPreview $preview): ?string
    {
        $pricing = $this->offer->pricing();
        $minimum = Money::of((float) $this->offer->min_margin);

        foreach ($preview->quotesByService as $service => $quote) {
            if ($quote === null || strtolower((string) $service) === $preview->chosenService()) {
                continue;
            }

            $price = $pricing->customerAmount($quote->amount, $quote->currency);

            if ($price !== null && ! Money::of($price)->minus(Money::of($quote->amount))->isLessThan($minimum)) {
                return (string) $service;
            }
        }

        return null;
    }
}
