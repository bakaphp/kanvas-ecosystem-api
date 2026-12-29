<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Baka\Support\Money;
use Baka\Support\Str;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Concerns\LocksOrderShipping;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\FreeShipping\Models\FreeShippingRule;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;
use Kanvas\Souk\Shipping\Tiers\Models\ShippingTier;

class RecordOrderShippingDetailsAction
{
    use LocksOrderShipping;

    public function __construct(protected Order $order, protected array $shipping, protected float $customerAmount)
    {
    }

    public static function wasQuotedAtCheckout(Order $order): bool
    {
        return isset($order->metadata['shipping'][ShippingConditionEnum::QUOTED_AT->value]);
    }

    public static function fromOrder(Order $order): self
    {
        return new self(
            order: $order,
            shipping: (array) ($order->metadata['shipping'] ?? []),
            customerAmount: (float) $order->shipping_price_gross_amount,
        );
    }

    public function execute(): ?OrderShippingDetail
    {
        $provider = Str::trimToNull($this->shipping[ShippingConditionEnum::PROVIDER->value] ?? null);

        if ($provider === null) {
            return null;
        }

        return $this->whileOrderIsLocked($this->order, fn (): OrderShippingDetail => $this->findOrCreate($provider));
    }

    private function findOrCreate(string $provider): OrderShippingDetail
    {
        return OrderShippingDetail::query()->firstOrCreate(
            [
                'orders_id' => $this->order->getId(),
                'shipping_service' => $this->shippingService($provider),
                'is_deleted' => 0,
            ],
            [
                'apps_id' => $this->order->apps_id,
                'companies_id' => $this->order->companies_id,
                'shipping_tiers_id' => $this->tierId(),
                'shipping_tier_offers_id' => $this->shipping[ShippingConditionEnum::TIER_OFFER_ID->value] ?? null,
                'customer_amount' => Money::cents(Money::of($this->customerAmount)),
                'carrier_amount' => $this->carrierAmount(),
                'currency' => $this->currency(),
                'free_shipping_rules_id' => $this->freeShippingRuleId(),
                'free_shipping_reason' => $this->shipping[ShippingConditionEnum::FREE_SHIPPING_REASON->value] ?? null,
                'created_at' => $this->order->created_at,
                'updated_at' => $this->order->created_at,
            ],
        );
    }

    private function shippingService(string $provider): string
    {
        $service = Str::trimToNull($this->shipping[ShippingConditionEnum::SERVICE->value] ?? null);

        return $service === null ? strtolower($provider) : ShippingServiceKey::matchKey($provider, $service);
    }

    private function currency(): string
    {
        return strtoupper((string) ($this->shipping[ShippingConditionEnum::CURRENCY->value] ?? $this->order->currency));
    }

    private function carrierAmount(): ?float
    {
        $amount = $this->shipping[ShippingConditionEnum::CARRIER_AMOUNT->value]
            ?? $this->shipping[ShippingConditionEnum::QUOTED_AMOUNT->value]
            ?? null;

        if ($amount === null && isset($this->shipping[ShippingConditionEnum::TIER->value])) {
            return null;
        }

        return Money::cents(Money::of((float) ($amount ?? $this->customerAmount)));
    }

    private function freeShippingRuleId(): ?int
    {
        $ruleId = $this->shipping[ShippingConditionEnum::FREE_SHIPPING_RULE_ID->value] ?? null;

        if (! is_numeric($ruleId)) {
            return null;
        }

        return FreeShippingRule::withTrashed()
            ->fromApp((int) $this->order->apps_id)
            ->fromCompany((int) $this->order->companies_id)
            ->whereKey((int) $ruleId)
            ->first()
            ?->getId();
    }

    private function tierId(): ?int
    {
        $code = Str::trimToNull($this->shipping[ShippingConditionEnum::TIER->value] ?? null);

        if ($code === null) {
            return null;
        }

        return ShippingTier::findByCode((int) $this->order->apps_id, (int) $this->order->companies_id, $code)?->getId();
    }
}
