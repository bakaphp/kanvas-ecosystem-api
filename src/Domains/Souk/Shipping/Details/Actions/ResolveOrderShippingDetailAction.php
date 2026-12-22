<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Details\Actions;

use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Shipping\Details\Models\OrderShippingDetail;
use Kanvas\Souk\Shipping\Support\ShippingServiceKey;

class ResolveOrderShippingDetailAction
{
    public function __construct(
        protected Order $order,
        protected string $provider,
        protected ?string $service = null,
    ) {
    }

    public function execute(): OrderShippingDetail
    {
        $detail = OrderShippingDetail::query()
            ->where('orders_id', $this->order->getId())
            ->notDeleted()
            ->where('shipping_service', 'like', strtolower($this->provider) . ':%')
            ->oldest('id')
            ->first();

        return $detail ?? OrderShippingDetail::query()->create([
            'apps_id' => $this->order->apps_id,
            'companies_id' => $this->order->companies_id,
            'orders_id' => $this->order->getId(),
            'shipping_service' => ShippingServiceKey::matchKey($this->provider, $this->service ?? 'default'),
            'customer_amount' => (float) $this->order->shipping_price_gross_amount,
            'carrier_amount' => 0,
            'currency' => strtoupper((string) $this->order->currency),
        ]);
    }
}
