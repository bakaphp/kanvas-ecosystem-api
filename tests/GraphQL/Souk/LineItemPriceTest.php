<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Models\VariantsChannels;
use Kanvas\Inventory\Variants\Models\VariantsWarehouses;
use Kanvas\Inventory\Variants\Services\VariantPriceService;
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

    public function testTheCatalogPriceIsTheOneOfTheChosenChannel(): void
    {
        $other = $this->otherChannel();
        $listed = Variants::findOrFail($this->variantId)->variantChannels()->firstOrFail();
        VariantsChannels::query()->insert([
            ...$listed->getRawOriginal(),
            'channels_id' => $other->getId(),
            'price' => 7.25,
        ]);
        $this->actAsCustomer();

        $this->assertEquals(7.25, $this->linePrice($this->draft(3.5, $other->getId())));
    }

    public function testAPriceKeptInAnotherWarehouseIsUsed(): void
    {
        $variant = Variants::findOrFail($this->variantId);
        $variant->variantChannels()->delete();
        $stock = $variant->variantWarehouses()->firstOrFail();
        $variant->variantWarehouses()->whereKeyNot($stock->getKey())->delete();
        $warehouse = $stock->warehouse->replicate(['uuid']);
        $warehouse->is_default = 0;
        $warehouse->saveOrFail();
        VariantsWarehouses::query()->whereKey($stock->getKey())->update([
            'warehouses_id' => $warehouse->getId(),
            'price' => 9.5,
        ]);
        $this->actAsCustomer();

        $this->assertEquals(9.5, $this->linePrice($this->draft(null)));
    }

    public function testADeletedChannelPriceIsNotCharged(): void
    {
        $variant = Variants::findOrFail($this->variantId);
        $variant->variantWarehouses()->update(['price' => 9.5]);
        $prices = new VariantPriceService($this->apps, $this->company);
        $this->assertEquals(100, $prices->getPrice($variant));

        $variant->variantChannels()->delete();

        $this->assertFalse($variant->channels()->exists());
        $this->assertEquals(9.5, $prices->getPrice($variant));
    }

    public function testACustomerEditKeepsThePriceStaffSet(): void
    {
        $order = $this->draft(3.5);

        $this->editAsCustomer($order, [['variant_id' => $this->variantId, 'quantity' => 2, 'price' => 0.01]]);

        $this->assertEquals(3.5, $this->linePrice($order));
    }

    public function testTwoLinesOfAVariantKeepTheirOwnPrice(): void
    {
        $order = $this->draft(3.5);
        $second = $order->items()->firstOrFail()->replicate(['uuid']);
        $second->unit_price_net_amount = 5;
        $second->saveOrFail();

        $this->editAsCustomer($order, [
            ['variant_id' => $this->variantId, 'quantity' => 1, 'price' => 5],
            ['variant_id' => $this->variantId, 'quantity' => 1, 'price' => 3.5],
        ]);

        $this->assertEqualsCanonicalizing([3.5, 5.0], $order->items()->pluck('unit_price_net_amount')->all());
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function editAsCustomer(Order $order, array $items): void
    {
        $this->apps->set('ALLOW_USERS_UPDATE_ORDERS', true);
        $customer = $this->actAsCustomer();
        Order::withoutSyncingToSearch(fn () => $order->updateQuietly([
            'users_id' => $customer->getId(),
            'companies_id' => $order->companies_id,
        ]));

        Order::withoutSyncingToSearch(fn () => $this->graphQL(
            'mutation ($id: ID!, $input: UpdateOrderInput!) { updateOrder(id: $id, input: $input) { order { id } } }',
            ['id' => $order->getId(), 'input' => ['items' => $items]],
            [],
            $this->cartHeaders()
        ))->assertGraphQLErrorFree();
    }

    private function otherChannel(): Channels
    {
        $channel = Channels::findOrFail($this->channelResponse['id'])->replicate(['uuid']);
        $channel->name = 'Other ' . uniqid();
        $channel->slug = 'other-' . uniqid();
        $channel->is_default = 0;
        $channel->saveOrFail();

        return $channel;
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

    private function draft(?float $price, ?int $channelId = null): Order
    {
        /** @var TestResponse $response */
        $response = Order::withoutSyncingToSearch(fn () => $this->graphQL(
            'mutation ($input: DraftOrderInput!) { createDraftOrder(input: $input) { id } }',
            ['input' => [
                'email' => fake()->email(),
                'region_id' => $this->region->getId(),
                'customer' => ['firstname' => 'Ana', 'lastname' => 'Test'],
                'items' => [[
                    'variant_id' => $this->variantId,
                    'quantity' => 1,
                    'price' => $price,
                    'channel_id' => $channelId,
                ]],
            ]],
            [],
            $this->cartHeaders()
        ));
        $response->assertGraphQLErrorFree();

        return Order::findOrFail($response->json('data.createDraftOrder.id'));
    }
}
