<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Baka\Support\Money;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kanvas\Connectors\Stripe\Services\StripePaymentService;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\Models\Order;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Stripe\PaymentIntent;
use Tests\Souk\Concerns\CreatesFreeShippingRules;

/**
 * Serial: it rewrites an app setting every parallel process reads.
 */
#[Group('serial')]
final class CheckoutChargeTest extends ShippingOrderBase
{
    use CreatesFreeShippingRules;

    public function setUp(): void
    {
        parent::setUp();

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

        $message = (string) $this->checkout($intentId)->json('errors.0.message');

        $this->assertStringContainsString('The payment does not cover the order total', $message);
        $this->assertStringContainsString($intentId, $message);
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

    public function testThePaidShippingPriceIsKeptWhenTheRateChanges(): void
    {
        $this->addToCart()->assertSuccessful();
        $this->applyShippingQuote()->assertSuccessful();
        $paidShipping = (float) ltrim($this->cartShipping()['value'], '+');
        $cartTotal = $this->graphQL('query { cart { total } }', [], [], $this->cartHeaders())->json('data.cart.total');
        $intentId = $this->charge(Money::minorUnits($cartTotal, 'USD'));

        $this->configureRateCards(function (array $cards): array {
            foreach ($cards['inposdom']['services']['ems']['zones'] as &$zone) {
                foreach ($zone['rates'] as &$rate) {
                    $rate['amount'] += 1000;
                }
            }

            return $cards;
        });

        $order = $this->orderFromResponse($this->placeOrderFromCart(['paymentIntent' => ['id' => $intentId]]));

        $this->assertEquals($paidShipping, (float) $order->shipping_price_net_amount);
        $this->assertSame($intentId, $order->payment_intent_id);
    }

    public function testAPriceSentByTheClientIsIgnored(): void
    {
        $intentId = $this->charge(2);

        $this->assertStringContainsString(
            'The payment does not cover the order total',
            (string) $this->checkout($intentId, price: 0.01)->getContent()
        );
    }

    public function testAPaidFreeShippingCouponIsKeptWhenItEndsBeforeTheOrder(): void
    {
        $this->addToCart()->assertSuccessful();
        $service = (string) collect($this->shippingQuotes())->sortBy('amount')->first()['service_code'];
        $this->applyShippingQuote($service)->assertSuccessful();
        $coupon = $this->createFreeShippingCoupon($this->company);
        $this->updateCodes([$coupon->code])->assertSuccessful();
        $cartTotal = $this->graphQL('query { cart { total } }', [], [], $this->cartHeaders())->json('data.cart.total');
        $intentId = $this->charge(Money::minorUnits($cartTotal, 'USD'));

        $coupon->update(['is_active' => false]);

        $order = $this->orderFromResponse($this->placeOrderFromCart(['paymentIntent' => ['id' => $intentId]]));

        $this->assertEquals(0.0, (float) $order->shipping_price_net_amount);
        $this->assertSame('coupon', $order->metadata['shipping']['free_shipping_reason']);
        $this->assertSame($intentId, $order->payment_intent_id);
    }

    public function testAPaymentInAnotherCurrencyIsRefused(): void
    {
        $intentId = $this->charge(100_000_000, 'jpy');

        $this->assertStringContainsString(
            'The payment currency does not match the order',
            (string) $this->checkout($intentId)->getContent()
        );
        $this->assertFalse(Order::where('payment_intent_id', $intentId)->exists());
    }

    public function testTheOrderIsSavedInTheChargedCurrency(): void
    {
        $intentId = $this->charge(100_000_000);
        $order = $this->orderFromResponse($this->checkout($intentId, currency: 'EUR'));

        $this->assertSame('USD', $order->currency);
    }

    private function charge(int $amount, string $currency = 'usd'): string
    {
        $intent = PaymentIntent::constructFrom([
            'id' => 'pi_' . uniqid(),
            'amount' => $amount,
            'currency' => $currency,
        ]);
        $stripe = Mockery::mock(StripePaymentService::class);
        $stripe->shouldReceive('validatePaymentIntent')->andReturn(['valid' => true, 'payment_intent' => $intent]);
        $this->app->bind(StripePaymentService::class, fn () => $stripe);

        return $intent->id;
    }

    private function checkout(
        string $intentId,
        array $headers = [],
        string $currency = 'USD',
        ?float $price = null
    ): TestResponse {
        return $this->graphQL(
            'mutation ($input: OrderCartInput!) {
                createOrderFromCart(input: $input) { order { id } message }
            }',
            ['input' => [
                'cartId' => 0,
                'metadata' => ['paymentIntent' => ['id' => $intentId]],
                'customer' => ['email' => fake()->email()],
                'currency' => $currency,
                'items' => [['variant_id' => $this->variantId, 'quantity' => 2, 'price' => $price]],
            ]],
            [],
            ['X-Kanvas-Location' => $this->company->branch->uuid, ...$headers]
        );
    }
}
