<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Testing\TestResponse;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;

class PaymentOwnershipTest extends OrderBase
{
    private string $variantId;

    public function setUp(): void
    {
        parent::setUp();

        $warehouse = ['id' => $this->warehouseResponse['id']];
        $product = $this->createProduct(attributes: [['name' => 'slots', 'value' => 100]])
            ->json('data.createProduct');
        $variant = $this->createVariant(
            productId: $product['id'],
            warehouseData: $warehouse,
            attributes: [['name' => 'timezone', 'value' => 'America/New_York']]
        )->json('data.createVariant');

        $this->addVariantToChannel(
            variantId: $variant['id'],
            channelId: $this->channelResponse['id'],
            warehouseData: $warehouse
        );
        $this->addVariantToWarehouse(
            variantId: $variant['id'],
            warehouseId: $this->warehouseResponse['id'],
            amount: 100
        );

        $this->variantId = $variant['id'];
    }

    public function testAnOrderCannotBePaidWithSomeoneElsesCard(): void
    {
        $order = $this->unpaidOrder();

        $response = $this->addPayment($order, $this->cardOf($this->createUser()));

        $this->assertSame('error', $response->json('data.addPaymentToOrder.status'));
        $this->assertSame(0, $order->payments()->count());
    }

    public function testAnOrderCanBePaidWithTheOwnCard(): void
    {
        $order = $this->unpaidOrder();
        $card = $this->cardOf(auth()->user());

        $response = $this->addPayment($order, $card);

        $this->assertSame('success', $response->json('data.addPaymentToOrder.status'));
        $this->assertSame($card->getId(), (int) $order->payments()->firstOrFail()->payment_methods_id);
    }

    public function testADeletedCardCannotPay(): void
    {
        $order = $this->unpaidOrder();
        $card = $this->cardOf(auth()->user());
        $card->is_deleted = 1;
        $card->saveOrFail();

        $this->assertSame('error', $this->addPayment($order, $card)->json('data.addPaymentToOrder.status'));
    }

    public function testCheckoutRefusesSomeoneElsesCard(): void
    {
        $response = $this->checkout([
            'data' => ['payment_methods_id' => $this->cardOf($this->createUser())->getId()],
        ]);

        $this->assertNull($response->json('data.createOrderFromCart.order.id'));
    }

    public function testCheckoutMetadataCannotSettleThePayment(): void
    {
        $response = $this->checkout([
            'data' => [
                'payment_methods_id' => $this->cardOf(auth()->user())->getId(),
                'status' => PaymentStatusEnum::PAID->value,
                'amount' => 0.01,
            ],
        ]);

        $order = Order::findOrFail($response->json('data.createOrderFromCart.order.id'));
        $payment = $order->payments()->firstOrFail();

        $this->assertSame(PaymentStatusEnum::PENDING->value, $payment->status);
        $this->assertEquals($order->getTotalDueAmount(), $payment->amount);
        $this->assertFalse($order->isPaid());
    }

    #[DataProvider('companyMetadataPaths')]
    public function testAWalletOrderCannotSpendAnotherCompanysBalance(bool $nested): void
    {
        $company = $this->createUser()->getCurrentCompany();
        $wallet = $company->createAppWallet($this->apps, ['name' => 'default']);
        $wallet->deposit(1000000, ['description' => 'Balance of another company']);
        $balance = $wallet->balanceFloat;
        $metadata = ['user_company_id' => $company->getId()];

        $response = $this->checkout($nested ? ['data' => $metadata] : $metadata, 'createOrderFromWalletCart');

        $this->assertNull($response->json('data.createOrderFromWalletCart.order.id'));
        $this->assertEquals($balance, $wallet->refresh()->balanceFloat);
    }

    public static function companyMetadataPaths(): array
    {
        return [
            'top level' => [false],
            'inside data' => [true],
        ];
    }

    #[DataProvider('unusableProcessors')]
    public function testAnUnusableProcessorIsAValidationError(array $processor, string $message): void
    {
        $response = $this->graphQL(
            'mutation ($input: PaymentMethodInput!) { createPaymentMethod(input: $input) { id } }',
            ['input' => ['expiration_date' => '2031-02', ...$processor]]
        );

        $this->assertStringContainsString($message, (string) $response->json('errors.0.message'));
    }

    public static function unusableProcessors(): array
    {
        return [
            'unknown' => [['processor' => 'manual', 'number' => '4111111111111111'], 'is not supported'],
            'missing' => [[], 'is required'],
        ];
    }

    private function unpaidOrder(): Order
    {
        return $this->createOrderFromCart(metadata: ['data' => []], variantId: $this->variantId);
    }

    private function cardOf(Users $user): PaymentMethods
    {
        $card = new PaymentMethods();
        $card->apps_id = $this->apps->getId();
        $card->users_id = $user->getId();
        $card->payment_ending_numbers = '4242';
        $card->payment_methods_brand = 'visa';
        $card->expiration_date = '2031-02';
        $card->zip_code = '10101';
        $card->processor = 'portal';
        $card->saveOrFail();

        return $card;
    }

    private function addPayment(Order $order, PaymentMethods $card): TestResponse
    {
        return $this->graphQL(
            'mutation ($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) { status message }
            }',
            [
                'orderID' => $order->getId(),
                'input' => ['payment_methods_id' => $card->getId(), 'payment_method' => 'CARD'],
            ],
            [],
            $this->locationHeaders()
        );
    }

    private function checkout(array $metadata, string $mutation = 'createOrderFromCart'): TestResponse
    {
        return $this->graphQL(
            "mutation (\$input: OrderCartInput!) { {$mutation}(input: \$input) { order { id } } }",
            ['input' => [
                'cartId' => 0,
                'metadata' => $metadata,
                'customer' => ['email' => fake()->email()],
                'currency' => 'USD',
                'items' => [['variant_id' => $this->variantId, 'quantity' => 1]],
            ]],
            [],
            $this->locationHeaders()
        );
    }

    private function locationHeaders(): array
    {
        return ['X-Kanvas-Location' => $this->company->branch->uuid];
    }
}
