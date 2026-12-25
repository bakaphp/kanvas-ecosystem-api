<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Souk\Orders\Models\Order;
use PHPUnit\Framework\Attributes\Group;
use Silber\Bouncer\BouncerFacade as Bouncer;

/**
 * Serial: it rewrites an app setting every parallel process reads.
 */
#[Group('serial')]
final class LineItemPriceTest extends ShippingOrderBase
{
    public function tearDown(): void
    {
        $this->apps->del('ALLOW_USERS_UPDATE_ORDERS');

        parent::tearDown();
    }

    public function testAnAdminSetsThePriceOfADraft(): void
    {
        $this->assertTrue(auth()->user()->isAdmin());

        $this->assertEquals(3.5, $this->linePrice($this->draft(3.5)));
    }

    public function testAnyoneElseGetsTheCatalogPrice(): void
    {
        $catalog = $this->linePrice($this->draft(null));
        $this->actAsCustomer();

        $this->assertGreaterThan(3.5, $catalog);
        $this->assertEquals($catalog, $this->linePrice($this->draft(3.5)));
    }

    public function testACustomerEditKeepsThePriceStaffSet(): void
    {
        $order = $this->draft(3.5);
        $this->apps->set('ALLOW_USERS_UPDATE_ORDERS', true);
        $customer = $this->actAsCustomer();
        Order::withoutSyncingToSearch(fn () => $order->updateQuietly([
            'users_id' => $customer->getId(),
            'companies_id' => $order->companies_id,
        ]));

        Order::withoutSyncingToSearch(fn () => $this->graphQL(
            'mutation ($id: ID!, $input: UpdateOrderInput!) { updateOrder(id: $id, input: $input) { order { id } } }',
            [
                'id' => $order->getId(),
                'input' => ['items' => [['variant_id' => $this->variantId, 'quantity' => 2, 'price' => 0.01]]],
            ],
            [],
            $this->cartHeaders()
        ))->assertGraphQLErrorFree();

        $this->assertEquals(3.5, $this->linePrice($order));
    }

    private function actAsCustomer(): mixed
    {
        $customer = $this->createUser();
        Bouncer::sync($customer)->roles([RolesEnums::USER->value]);
        Bouncer::refreshFor($customer);
        $this->actingAs($customer, 'api');
        $this->assertFalse($customer->isAdmin());

        return $customer;
    }

    private function linePrice(Order $order): float
    {
        return (float) $order->items()->firstOrFail()->unit_price_net_amount;
    }

    private function draft(?float $price): Order
    {
        /** @var TestResponse $response */
        $response = Order::withoutSyncingToSearch(fn () => $this->graphQL(
            'mutation ($input: DraftOrderInput!) { createDraftOrder(input: $input) { id } }',
            ['input' => [
                'email' => fake()->email(),
                'region_id' => $this->region->getId(),
                'customer' => ['firstname' => 'Ana', 'lastname' => 'Test'],
                'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'price' => $price]],
            ]],
            [],
            $this->cartHeaders()
        ));
        $response->assertGraphQLErrorFree();

        return Order::findOrFail($response->json('data.createDraftOrder.id'));
    }
}
