<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Testing\TestResponse;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Models\VariantsChannels;
use Kanvas\Inventory\Variants\Models\VariantsWarehouses;
use Kanvas\Payments\Models\PaymentMethods;
use PHPUnit\Framework\Attributes\DataProvider;

final class OpenAmountCheckoutTest extends ShippingOrderBase
{
    public function testATopUpIsSoldAndPaidAtTheAmountTheCustomerChose(): void
    {
        $this->setCatalogPrice(0);
        $this->markOpenAmount();

        $response = $this->checkout(600, $this->paymentMethodId());
        $this->assertNull($response->json('errors.0.message'));
        $order = $this->orderFromResponse($response);

        $this->assertEquals(600, $order->getTotalDueAmount());
        $this->assertEquals(600, $order->items()->firstOrFail()->unit_price_net_amount);
        $this->assertEquals(600, $order->payments()->firstOrFail()->amount);
        $this->assertFalse($order->isPaid());
    }

    public function testTheChosenAmountWinsOverACatalogPrice(): void
    {
        $this->setCatalogPrice(100);
        $this->markOpenAmount();

        $this->assertEquals(600, $this->orderFromResponse($this->checkout(600))->getTotalDueAmount());
    }

    #[DataProvider('notOpenValues')]
    public function testAnyOtherVariantKeepsItsCatalogPrice(mixed $value): void
    {
        $this->setCatalogPrice(100);

        if ($value !== null) {
            $this->markOpenAmount($value);
        }

        $this->assertEquals(100, $this->orderFromResponse($this->checkout(0.01))->getTotalDueAmount());
    }

    public static function notOpenValues(): array
    {
        return [
            'no attribute' => [null],
            'turned off' => ['0'],
            'false' => ['false'],
        ];
    }

    #[DataProvider('refusedAmounts')]
    public function testAnOpenAmountMustBePositive(?float $amount): void
    {
        $this->setCatalogPrice(0);
        $this->markOpenAmount();

        $response = $this->checkout($amount);

        $this->assertNull($response->json('data.createOrderFromCart.order.id'));
        $this->assertStringContainsString('needs an amount greater than zero', (string) $response->getContent());
    }

    public static function refusedAmounts(): array
    {
        return [
            'missing' => [null],
            'zero' => [0.0],
            'negative' => [-600.0],
            'less than a cent' => [0.001],
        ];
    }

    private function markOpenAmount(mixed $value = '1'): void
    {
        $variant = Variants::findOrFail($this->variantId);
        $variant->addAttributes(auth()->user(), [['name' => 'Open Amount', 'value' => $value]]);

        $this->assertNotNull($variant->getAttributeBySlug('open-amount'));
    }

    private function setCatalogPrice(float $price): void
    {
        VariantsWarehouses::where('products_variants_id', $this->variantId)->update(['price' => $price]);
        VariantsChannels::where('products_variants_id', $this->variantId)->update([
            'price' => $price,
            'discounted_price' => 0,
        ]);
    }

    private function paymentMethodId(): int
    {
        $method = new PaymentMethods();
        $method->apps_id = $this->apps->getId();
        $method->users_id = auth()->user()->getId();
        $method->payment_ending_numbers = '4242';
        $method->payment_methods_brand = 'visa';
        $method->expiration_date = '2031-02';
        $method->zip_code = '10101';
        $method->processor = 'portal';
        $method->saveOrFail();

        return $method->getId();
    }

    private function checkout(?float $price, ?int $paymentMethodId = null): TestResponse
    {
        return $this->graphQL(
            'mutation ($input: OrderCartInput!) {
                createOrderFromCart(input: $input) { order { id } message }
            }',
            ['input' => [
                'cartId' => 0,
                'metadata' => ['data' => array_filter(['payment_methods_id' => $paymentMethodId])],
                'customer' => ['email' => fake()->email()],
                'currency' => 'USD',
                'items' => [['variant_id' => $this->variantId, 'quantity' => 1, 'price' => $price]],
            ]],
            [],
            $this->cartHeaders()
        );
    }
}
