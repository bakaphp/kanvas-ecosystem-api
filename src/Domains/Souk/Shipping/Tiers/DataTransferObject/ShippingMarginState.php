<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\DataTransferObject;

use Baka\Support\Money;
use Illuminate\Support\Carbon;
use Kanvas\Souk\Shipping\Tiers\Enums\ShippingMarginSourceEnum;

final readonly class ShippingMarginState
{
    public function __construct(
        public ?float $margin = null,
        public ?string $service = null,
        public ?float $carrierAmount = null,
        public ?float $alertedMargin = null,
        public ?float $acceptedMargin = null,
        public ?string $alertedAt = null,
        public ?string $checkedAt = null,
    ) {
    }

    public static function fromArray(?array $state): self
    {
        return new self(
            margin: $state['margin'] ?? null,
            service: $state['service'] ?? null,
            carrierAmount: $state['carrier_amount'] ?? null,
            alertedMargin: $state['alerted_margin'] ?? null,
            acceptedMargin: $state['accepted_margin'] ?? null,
            alertedAt: $state['alerted_at'] ?? null,
            checkedAt: $state['checked_at'] ?? null,
        );
    }

    public function observe(
        ShippingMarginSourceEnum $source,
        ShippingMarginObservation $observation,
        float $minimum,
    ): self {
        $now = Carbon::now()->toIso8601String();
        $margin = Money::of($observation->margin);

        if (! $margin->isLessThan(Money::of($minimum))) {
            return new self(
                margin: $observation->margin,
                service: $observation->service,
                carrierAmount: $observation->carrierAmount,
                checkedAt: $now,
            );
        }

        $raise = match (true) {
            $this->acceptedMargin !== null => $source->exceedsAccepted($margin, Money::of($this->acceptedMargin)),
            default => $this->alertedMargin === null,
        };

        return new self(
            margin: $observation->margin,
            service: $observation->service,
            carrierAmount: $observation->carrierAmount,
            alertedMargin: $raise ? $observation->margin : $this->alertedMargin,
            acceptedMargin: $raise ? null : $this->acceptedMargin,
            alertedAt: $raise ? $now : $this->alertedAt,
            checkedAt: $now,
        );
    }

    public function raisedSince(self $previous): bool
    {
        return $this->isOpen()
            && ($previous->alertedAt !== $this->alertedAt || ! $previous->isOpen());
    }

    public function isOpen(): bool
    {
        return $this->alertedMargin !== null && $this->acceptedMargin === null;
    }

    public function accept(): self
    {
        return new self(
            margin: $this->margin,
            service: $this->service,
            carrierAmount: $this->carrierAmount,
            alertedMargin: $this->alertedMargin,
            acceptedMargin: $this->margin,
            alertedAt: $this->alertedAt,
            checkedAt: $this->checkedAt,
        );
    }

    public function toArray(): array
    {
        return [
            'margin' => $this->margin,
            'service' => $this->service,
            'carrier_amount' => $this->carrierAmount,
            'alerted_margin' => $this->alertedMargin,
            'accepted_margin' => $this->acceptedMargin,
            'alerted_at' => $this->alertedAt,
            'checked_at' => $this->checkedAt,
        ];
    }
}
