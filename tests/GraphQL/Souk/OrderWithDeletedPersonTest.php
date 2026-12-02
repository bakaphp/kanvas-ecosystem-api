<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Kanvas\Guild\Customers\Models\People;

final class OrderWithDeletedPersonTest extends OrderBase
{
    public function testAnOrderWhosePersonWasDeletedIsStillListed(): void
    {
        $productResponse = $this->createProduct()->json()['data']['createProduct'];

        $variantResponse = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: ['id' => $this->warehouseResponse['id']],
        )->json()['data']['createVariant'];

        $this->addVariantToChannel(
            variantId: $variantResponse['id'],
            channelId: $this->channelResponse['id'],
            warehouseData: ['id' => $this->warehouseResponse['id']],
        );

        $this->addVariantToWarehouse(
            variantId: $variantResponse['id'],
            warehouseId: $this->warehouseResponse['id'],
            amount: 10
        );

        $order = $this->createOrderFromCart(metadata: ['data' => []], variantId: $variantResponse['id']);

        People::query()->whereKey($order->people_id)->update(['is_deleted' => 1]);

        $response = $this->graphQL('
            query ($id: Mixed) {
                orders(where: { column: ID, operator: EQ, value: $id }) {
                    data {
                        id
                        people { id }
                    }
                }
            }
        ', ['id' => $order->getId()]);

        $response->assertSuccessful();
        $this->assertArrayNotHasKey('errors', $response->json());
        $this->assertSame(
            ['id' => (string) $order->getId(), 'people' => null],
            $response->json('data.orders.data.0')
        );
    }
}
