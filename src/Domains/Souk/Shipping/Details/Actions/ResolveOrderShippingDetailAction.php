<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Concerns\LocksOrderShipping;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Enums\ShippingConditionEnum;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;

class ResolveOrderShippingDetailAction
{
    use LocksOrderShipping;

    public function __construct(protected Order $order, protected string $provider, protected ?string $service = null)
    {
    }

    public function execute(): OrderShippingDetail
    {
        return $this->existing() ?? $this->whileOrderIsLocked(
            $this->order,
            fn (): OrderShippingDetail => $this->existing() ?? $this->fromQuotedShipping() ?? $this->unquoted()
        );
    }

    private function existing(): ?OrderShippingDetail
    {
        return OrderShippingDetail::query()
            ->where('orders_id', $this->order->getId())
            ->notDeleted()
            ->where('shipping_service', 'like', strtolower($this->provider) . ':%')
            ->oldest('id')
            ->first();
    }

    private function fromQuotedShipping(): ?OrderShippingDetail
    {
        $quotedProvider = (string) ($this->order->metadata['shipping'][ShippingConditionEnum::PROVIDER->value] ?? '');

        if (strtolower($quotedProvider) !== strtolower($this->provider)) {
            return null;
        }

        return RecordOrderShippingDetailsAction::fromOrder($this->order)->execute();
    }

    private function unquoted(): OrderShippingDetail
    {
        if (RecordOrderShippingDetailsAction::wasQuotedAtCheckout($this->order)) {
            RecordOrderShippingDetailsAction::fromOrder($this->order)->execute();
        }

        $priceIsRecorded = $this->order->shippingDetails()->exists();

        return OrderShippingDetail::query()->create([
            'apps_id' => $this->order->apps_id,
            'companies_id' => $this->order->companies_id,
            'orders_id' => $this->order->getId(),
            'shipping_service' => ShippingServiceKey::matchKey($this->provider, $this->service ?? 'default'),
            'customer_amount' => $priceIsRecorded ? 0 : (float) $this->order->shipping_price_gross_amount,
            'carrier_amount' => 0,
            'currency' => strtoupper((string) $this->order->currency),
        ]);
    }
}
