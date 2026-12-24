<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kanvas\Connectors\Stripe\Services\StripePaymentService;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\Models\Order;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Stripe\PaymentIntent;

/**
 * Serial: it rewrites an app setting every parallel process reads.
 */
#[Group('serial')]
final class CheckoutChargeTest extends OrderBase
{
    private string $variantId;

    public function setUp(): void
    {
        parent::setUp();

        $product = $this->createProduct()->json('data.createProduct');
        $this->variantId = $this->createVariant(
            productId: $product['id'],
            warehouseData: ['id' => $this->warehouseResponse['id']],
        )->json('data.createVariant.id');
        $this->addVariantToChannel(
            variantId: $this->variantId,
            channelId: $this->channelResponse['id'],
            warehouseData: ['id' => $this->warehouseResponse['id']],
        );
        $this->addVariantToWarehouse(
            variantId: $this->variantId,
            warehouseId: $this->warehouseResponse['id'],
            amount: 100,
        );

        $this->apps->set(ConfigurationEnum::ALLOW_NO_PAYMENT_ORDER->value, false);
    }

    public function tearDown(): void
    {
        $this->apps->set(ConfigurationEnum::ALLOW_NO_PAYMENT_ORDER->value, true);

        parent::tearDown();
    }

    public function testAChargeBelowTheTotalIsRefused(): void
    {
        $intentId = $this->charge(1);

        $this->assertStringContainsString(
            'The payment does not cover the order total',
            (string) $this->checkout($intentId)->getContent()
        );
        $this->assertFalse(Order::where('payment_intent_id', $intentId)->exists());
    }

    public function testAChargeThatCoversTheTotalCreatesTheOrder(): void
    {
        $intentId = $this->charge(100_000_000);

        $this->assertNotNull($this->checkout($intentId)->json('data.createOrderFromCart.order.id'));
    }

    public function testAPaymentIsNotReusedBySomeoneElse(): void
    {
        $intentId = $this->charge(100_000_000);
        $orderId = $this->checkout($intentId)->json('data.createOrderFromCart.order.id');
        $this->assertSame($orderId, $this->checkout($intentId)->json('data.createOrderFromCart.order.id'));

        Order::withoutSyncingToSearch(fn () => Order::find($orderId)->updateQuietly(['users_id' => 0]));

        $this->assertStringContainsString(
            'This payment was already used',
            (string) $this->checkout($intentId)->getContent()
        );
    }

    public function testAnEmptyCartIsNotAFullDiscount(): void
    {
        $cartId = (string) Str::uuid();

        $this->assertStringContainsString(
            'The payment does not cover the order total',
            (string) $this->checkout($cartId, ['X-Kanvas-Identifier' => $cartId])->getContent()
        );
    }

    private function charge(int $cents): string
    {
        $intent = PaymentIntent::constructFrom([
            'id' => 'pi_' . uniqid(),
            'amount' => $cents,
            'currency' => 'usd',
        ]);
        $stripe = Mockery::mock(StripePaymentService::class);
        $stripe->shouldReceive('validatePaymentIntent')->andReturn(['valid' => true, 'payment_intent' => $intent]);
        $this->app->bind(StripePaymentService::class, fn () => $stripe);

        return $intent->id;
    }

    private function checkout(string $intentId, array $headers = []): TestResponse
    {
        return $this->graphQL(
            'mutation ($input: OrderCartInput!) {
                createOrderFromCart(input: $input) { order { id } message }
            }',
            ['input' => [
                'cartId' => 0,
                'metadata' => ['paymentIntent' => ['id' => $intentId]],
                'customer' => ['email' => fake()->email()],
                'currency' => 'USD',
                'items' => [['variant_id' => $this->variantId, 'quantity' => 2]],
            ]],
            [],
            ['X-Kanvas-Location' => $this->company->branch->uuid, ...$headers]
        );
    }
}
