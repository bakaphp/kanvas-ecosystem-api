<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Warehouses\Models\Warehouses;

class OrderSubtotalRoundingTest extends ShippingOrderBase
{
    public function testTheOrderKeepsTheCentsOfTheCartSubtotal(): void
    {
        $variant = Variants::findOrFail($this->variantId);
        $variant->updatePriceInWarehouse(Warehouses::findOrFail($this->warehouseResponse['id']), 61.54);
        $variant->updatePriceInChannel(Channels::findOrFail($this->channelResponse['id']), 61.54);

        $this->addToCart()->assertSuccessful();
        $quote = $this->shippingQuotes()['ems'];
        $this->applyShippingQuote()->assertSuccessful();

        $order = $this->orderFromResponse($this->placeOrderFromCart());

        $this->assertEquals(61.54, (float) $order->total_gross_amount);
        $this->assertEquals(round(61.54 + $quote['amount'], 2), round((float) $order->total_net_amount, 2));
    }
}
