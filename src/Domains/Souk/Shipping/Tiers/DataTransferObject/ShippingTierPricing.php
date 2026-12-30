<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

use Baka\Support\Money;
use Brick\Math\RoundingMode;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingTierPricingModeEnum;

final readonly class ShippingTierPricing
{
    private const int PERCENT_SCALE = 6;

    public function __construct(
        public ShippingTierPricingModeEnum $mode,
        public ?float $markupPercent = null,
        public ?float $markupAmount = null,
        public ?string $markupCurrency = null,
        public array $fixedPrices = [],
    ) {
    }

    public static function fromInput(array $input): self
    {
        $prices = [];

        foreach ($input['prices'] ?? [] as $price) {
            $data = ShippingTierPrice::fromInput($price);
            $prices[$data->currency] = $data->amount;
        }

        return new self(
            mode: ShippingTierPricingModeEnum::from(strtolower((string) ($input['pricing_mode'] ?? 'carrier'))),
            markupPercent: isset($input['markup_percent']) ? (float) $input['markup_percent'] : null,
            markupAmount: isset($input['markup_amount']) ? (float) $input['markup_amount'] : null,
            markupCurrency: isset($input['markup_currency'])
                ? strtoupper(trim((string) $input['markup_currency']))
                : null,
            fixedPrices: $prices,
        );
    }

    public function customerAmount(float $carrierAmount, string $currency): ?float
    {
        return match ($this->mode) {
            ShippingTierPricingModeEnum::CARRIER => Money::cents($carrierAmount),
            ShippingTierPricingModeEnum::CARRIER_PLUS => $this->carrierPlusAmount($carrierAmount, $currency),
            ShippingTierPricingModeEnum::FIXED => $this->fixedAmount($currency),
        };
    }

    private function carrierPlusAmount(float $carrierAmount, string $currency): ?float
    {
        if ($this->markupAmount !== null && strcasecmp((string) $this->markupCurrency, $currency) !== 0) {
            return null;
        }

        $carrier = Money::of($carrierAmount);
        $percentFactor = Money::of($this->markupPercent ?? 0)
            ->dividedBy(100, self::PERCENT_SCALE, RoundingMode::HalfUp);

        return Money::cents(Money::sum($carrier, $carrier->multipliedBy($percentFactor), $this->markupAmount ?? 0));
    }

    private function fixedAmount(string $currency): ?float
    {
        $amount = $this->fixedPrices[strtoupper($currency)] ?? null;

        return $amount === null ? null : Money::cents($amount);
    }
}
