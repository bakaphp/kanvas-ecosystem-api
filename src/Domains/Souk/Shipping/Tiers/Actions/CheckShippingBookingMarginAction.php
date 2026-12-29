<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Actions;

use Baka\Support\Money;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingMarginObservation;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingMarginSourceEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;

class CheckShippingBookingMarginAction
{
    public function __construct(protected OrderShippingDetail $detail)
    {
    }

    public function execute(): bool
    {
        $offer = $this->monitoredOffer();

        if ($offer === null) {
            return false;
        }

        $customerAmount = $this->customerAmount($offer);

        if ($customerAmount === null) {
            return false;
        }

        $charge = Money::of($this->detail->carrier_charge);
        $quoted = Money::of($this->detail->carrier_amount);
        $margin = Money::of($customerAmount)->minus($charge);
        $isBelowMinimum = $margin->isLessThan(Money::of((float) $offer->min_margin));

        if ($isBelowMinimum && ! $charge->isGreaterThan($quoted)) {
            return false;
        }

        $observation = new ShippingMarginObservation(
            margin: Money::cents($margin),
            service: $this->detail->shipping_service,
            carrierAmount: Money::cents($charge),
            destination: $offer->destinationLabel(),
            previousMargin: Money::cents(Money::of($customerAmount)->minus($quoted)),
            previousService: $this->detail->shipping_service,
            previousCarrierAmount: Money::cents($quoted),
        );

        $raised = new TrackShippingTierOfferMarginAction(
            offer: $offer,
            source: ShippingMarginSourceEnum::BOOKING,
            observation: $observation,
        )->execute();

        if ($raised) {
            new SendShippingMarginAlertAction(
                offer: $offer,
                source: ShippingMarginSourceEnum::BOOKING,
                observation: $observation,
                alternativeService: rescue(fn (): ?string => $this->cheaperService($offer)),
            )->execute();
        }

        return $raised;
    }

    private function monitoredOffer(): ?ShippingTierOffer
    {
        if (
            $this->detail->carrier_charge === null
            || $this->detail->carrier_amount === null
            || $this->detail->shipping_tier_offers_id === null
        ) {
            return null;
        }

        return ShippingTierOffer::query()
            ->fromApp($this->detail->apps_id)
            ->fromCompany($this->detail->companies_id)
            ->notDeleted()
            ->whereNotNull('min_margin')
            ->where('min_margin_currency', $this->detail->currency)
            ->find($this->detail->shipping_tier_offers_id);
    }

    private function customerAmount(ShippingTierOffer $offer): ?float
    {
        if ($this->detail->free_shipping_reason === null) {
            return (float) $this->detail->customer_amount;
        }

        return $offer->pricing()->customerAmount((float) $this->detail->carrier_amount, $this->detail->currency);
    }

    private function cheaperService(ShippingTierOffer $offer): ?string
    {
        $previews = new QuoteShippingTierOfferAction($offer)->execute();
        $preview = reset($previews);

        if ($preview === false) {
            return null;
        }

        $quotes = array_change_key_case(array_filter($preview->quotesByService));
        $booked = $quotes[strtolower($this->detail->shipping_service)] ?? null;

        if ($booked === null) {
            return null;
        }

        $cheaper = array_filter($quotes, fn ($quote): bool => $quote->amount < $booked->amount);
        uasort($cheaper, fn ($a, $b): int => $a->amount <=> $b->amount);

        return array_key_first($cheaper);
    }
}
