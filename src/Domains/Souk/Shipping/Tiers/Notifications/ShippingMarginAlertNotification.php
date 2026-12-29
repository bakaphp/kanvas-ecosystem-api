<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Notifications;

use Baka\Support\Money;
use Kanvas\Notifications\Notification;
use Kanvas\Souk\Shipping\Tiers\DataTransferObject\ShippingMarginObservation;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingMarginSourceEnum;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTierOffer;
use Kanvas\Templates\Actions\RenderTemplateAction;
use Override;

class ShippingMarginAlertNotification extends Notification
{
    public const string TEMPLATE = 'owner-shipping-margin-alert';

    private const string PACKAGED_TEMPLATE = 'views/emails/souk/shippingMarginAlert.twig';

    public function __construct(
        ShippingTierOffer $offer,
        ShippingMarginSourceEnum $source,
        ShippingMarginObservation $observation,
        ?string $alternativeService = null,
    ) {
        parent::__construct($offer, [
            'app' => $offer->app,
            'company' => $offer->company,
        ]);

        $currency = (string) $offer->min_margin_currency;
        $money = fn (?float $amount): ?string => $amount === null ? null : Money::format($amount, $currency);
        $subject = 'Shipping margin below minimum: ' . $offer->tier->name . ' to ' . $observation->destination;

        $this->setTemplateName(self::TEMPLATE);
        $this->setSubject($subject);
        $this->setData([
            'message' => $subject . ' (' . $money($observation->margin) . ')',
            'offer_id' => $offer->getId(),
            'source' => $source->value,
            'tier' => $offer->tier->name,
            'destination' => $observation->destination,
            'minimum_margin' => $money((float) $offer->min_margin),
            'current_margin' => $money($observation->margin),
            'previous_margin' => $money($observation->previousMargin),
            'service' => $observation->service,
            'carrier_amount' => $money($observation->carrierAmount),
            'previous_service' => $observation->previousService,
            'previous_carrier_amount' => $money($observation->previousCarrierAmount),
            'alternative_service' => $alternativeService,
        ]);

        $this->channels = ['mail', 'database'];
    }

    #[Override]
    public function getEmailContent(): string
    {
        return new RenderTemplateAction($this->app, $this->company)->renderNamedOrPackaged(
            self::TEMPLATE,
            $this->getData(),
            self::PACKAGED_TEMPLATE
        );
    }
}
