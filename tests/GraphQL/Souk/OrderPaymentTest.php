<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Users\Models\Users;

class OrderPaymentTest extends OrderBase
{
    protected string $variantId;

    public function setUp(): void
    {
        parent::setUp();

        $productResponse = $this->createProduct(attributes: [
            [
                'name' => 'slots',
                'value' => 100,
            ],
        ])->json()['data']['createProduct'];

        $variantResponse = $this->createVariant(
            productId: $productResponse['id'],
            warehouseData: [
                'id' => $this->warehouseResponse['id'],
            ],
            attributes: [
                [
                    'name' => 'timezone',
                    'value' => 'America/New_York',
                ],
            ]
        )->json()['data']['createVariant'];

        $this->addVariantToChannel(
            variantId: $variantResponse['id'],
            channelId: $this->channelResponse['id'],
            warehouseData: [
                'id' => $this->warehouseResponse['id'],
            ]
        );

        $this->addVariantToWarehouse(
            variantId: $variantResponse['id'],
            warehouseId: $this->warehouseResponse['id'],
            amount: 100
        );

        $this->variantId = $variantResponse['id'];
    }

    public function testAddCashPaymentToOrder(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $response = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    message
                    payment {
                        id
                        status
                    }
                    order {
                        id
                    }
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $data = $response->json('data.addPaymentToOrder');
        $this->assertEquals('success', $data['status']);
        $this->assertEquals(PaymentStatusEnum::PAID->value, $data['payment']['status']);
    }

    public function testPaymentAmountDefaultsToNetTotalAfterOrderDiscount(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );
        $order->updateQuietly([
            'total_gross_amount' => 100.0,
            'total_net_amount' => 70.0,
        ]);

        $this->addCashPayment($order);

        $payment = Payments::where('payable_id', $order->id)
            ->where('payable_type', get_class($order))
            ->firstOrFail();
        $this->assertEquals(70.0, (float) $payment->amount);
    }

    public function testPaymentAmountMatchesOrderTotalWhenOrderHasNoDiscount(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );
        $order->updateQuietly([
            'total_gross_amount' => 100.0,
            'total_net_amount' => 100.0,
        ]);

        $this->addCashPayment($order);

        $payment = Payments::where('payable_id', $order->id)
            ->where('payable_type', get_class($order))
            ->firstOrFail();
        $this->assertEquals(100.0, (float) $payment->amount);
    }

    public function testAnOrderCannotBePaidWithACardOfAnotherUser(): void
    {
        $order = $this->createOrderFromCart(metadata: ['data' => []], variantId: $this->variantId);
        $card = $this->savedCard(Users::factory()->create());

        $result = $this->payWithCard($order, $card);

        $this->assertSame('error', $result['status']);
        $this->assertSame('Payment method not found', $result['message']);
        $this->assertSame(0, $order->payments()->count());
    }

    public function testAnOrderCannotBePaidWithADeletedCard(): void
    {
        $order = $this->createOrderFromCart(metadata: ['data' => []], variantId: $this->variantId);
        $card = $this->savedCard(auth()->user(), ['is_deleted' => 1]);

        $result = $this->payWithCard($order, $card);

        $this->assertSame('error', $result['status']);
        $this->assertSame('Payment method not found', $result['message']);
        $this->assertSame(0, $order->payments()->count());
    }

    public function testAnOrderCanBePaidWithTheOwnCard(): void
    {
        $order = $this->createOrderFromCart(metadata: ['data' => []], variantId: $this->variantId);
        $card = $this->savedCard(auth()->user());

        $this->assertSame('success', $this->payWithCard($order, $card)['status']);
        $this->assertSame($card->getId(), (int) $order->payments()->firstOrFail()->payment_methods_id);
    }

    public function testCheckoutMetadataCannotCarryACardOfAnotherUser(): void
    {
        $card = $this->savedCard(Users::factory()->create());

        foreach ([[], ['payment_intent_id' => 'pi_' . uniqid()], ['payment_method_type' => 'cash']] as $extra) {
            $this->checkoutWithCard($card, $extra)->assertGraphQLErrorMessage('Payment method not found');
        }

        $this->assertSame(0, Payments::where('payment_methods_id', $card->getId())->count());
    }

    public function testCheckoutMetadataCanCarryTheOwnCard(): void
    {
        $card = $this->savedCard(auth()->user());

        $this->checkoutWithCard($card)->assertGraphQLErrorFree();

        $this->assertSame(1, Payments::where('payment_methods_id', $card->getId())->count());
    }

    public function testCheckoutMetadataCannotSetThePaymentStatusOrAmount(): void
    {
        $card = $this->savedCard(auth()->user());

        $this->checkoutWithCard($card, [
            'status' => PaymentStatusEnum::PAID->value,
            'amount' => 0.01,
            'payment_intent_id' => 'pi_' . uniqid(),
        ])->assertGraphQLErrorFree();

        $payment = Payments::where('payment_methods_id', $card->getId())->firstOrFail();

        $this->assertSame(PaymentStatusEnum::PENDING->value, $payment->status);
        $this->assertSame($payment->payable->getTotalDueAmount(), (float) $payment->amount);
        $this->assertNull($payment->payment_intent_id);
        $this->assertFalse($payment->payable->isPaid());
        $this->assertNotSame(PaymentStatusEnum::PAID->value, $payment->payable->payment_status);
    }

    private function savedCard(Users $owner, array $attributes = []): PaymentMethods
    {
        return PaymentMethods::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $owner->getId(),
            'payment_ending_numbers' => '1111',
            'payment_methods_brand' => 'visa',
            'expiration_date' => '2030-12',
            'processor' => 'portal',
            ...$attributes,
        ]);
    }

    private function payWithCard(Order $order, PaymentMethods $card): array
    {
        return $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    message
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_methods_id' => $card->getId(),
                'payment_method' => 'CARD',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ])->json('data.addPaymentToOrder');
    }

    private function checkoutWithCard(PaymentMethods $card, array $data = []): TestResponse
    {
        return $this->graphQL('
            mutation createOrderFromCart($input: OrderCartInput!) {
                createOrderFromCart(input: $input) {
                    order {
                        id
                    }
                }
            }
        ', [
            'input' => [
                'cartId' => 0,
                'metadata' => ['data' => ['payment_methods_id' => $card->getId(), ...$data]],
                'customer' => ['email' => fake()->email()],
                'items' => [['variant_id' => $this->variantId, 'quantity' => 1]],
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);
    }

    private function addCashPayment(Order $order): void
    {
        $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ])->assertSuccessful();
    }

    public function testMakePaymentIntentFromOrderReassignsPendingPaymentToProcessor(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $creator = Users::factory()->create();
        $payment = $this->makePendingPaymentFor($order, $creator, PaymentStatusEnum::PENDING->value);

        $this->graphQL('
            mutation makePaymentIntentFromOrder($orderID: ID!) {
                makePaymentIntentFromOrder(orderID: $orderID) {
                    message
                }
            }
        ', ['orderID' => $order->id])->assertSuccessful();

        $payment->refresh();
        $this->assertSame(auth()->user()->getId(), (int) $payment->users_id);
        $this->assertNotSame($creator->getId(), (int) $payment->users_id);
    }

    public function testMakePaymentIntentFromOrderDoesNotReassignNonPendingPayment(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $creator = Users::factory()->create();
        $payment = $this->makePendingPaymentFor($order, $creator, PaymentStatusEnum::WAITING_DEVICE_DATA->value);

        $this->graphQL('
            mutation makePaymentIntentFromOrder($orderID: ID!) {
                makePaymentIntentFromOrder(orderID: $orderID) {
                    message
                }
            }
        ', ['orderID' => $order->id])->assertSuccessful();

        $payment->refresh();
        $this->assertSame($creator->getId(), (int) $payment->users_id);
    }

    private function makePendingPaymentFor(Order $order, Users $creator, string $status): Payments
    {
        return $order->payments()->create([
            'amount' => 100,
            'payment_date' => date('Y-m-d'),
            'concept' => 'intent test payment',
            'users_id' => $creator->getId(),
            'companies_id' => $order->companies_id,
            'status' => $status,
        ]);
    }

    public function testAddBankTransferPaymentToOrder(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $response = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    message
                    payment {
                        id
                        status
                    }
                    order {
                        id
                    }
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'BANK_TRANSFER',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $data = $response->json('data.addPaymentToOrder');
        $this->assertEquals('success', $data['status']);
        $this->assertEquals(PaymentStatusEnum::PENDING->value, $data['payment']['status']);
    }

    public function testAddCardPaymentToOrderWithPaymentMethod(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $paymentMethod = $this->addPaymentMethod($this->company, $this->getCardData());

        $response = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    message
                    payment {
                        id
                        status
                    }
                    order {
                        id
                    }
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_methods_id' => $paymentMethod['id'],
                'payment_method' => 'CARD',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $data = $response->json('data.addPaymentToOrder');
        $this->assertEquals('success', $data['status']);
        $this->assertEquals(PaymentStatusEnum::PENDING->value, $data['payment']['status']);
    }

    public function testAddPaymentToOrderRequiresPaymentMethodIdForCard(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $response = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    message
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CARD',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $data = $response->json('data.addPaymentToOrder');
        $this->assertEquals('error', $data['status']);
        $this->assertEquals('Payment method not found', $data['message']);
    }

    public function testAddPaymentBlockedWhenOrderIsPaid(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        // Pay with cash first
        $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        // Try to add another payment
        $response = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    message
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $data = $response->json('data.addPaymentToOrder');
        $this->assertEquals('error', $data['status']);
        $this->assertEquals('Order is already paid', $data['message']);
    }

    public function testAddPaymentBlockedWhenOrderHasAuthorizedPayment(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        // Create an authorized payment directly in DB
        $order->payments()->create([
            'amount' => $order->getTotalAmount(),
            'payment_date' => date('Y-m-d'),
            'concept' => 'Test authorized payment',
            'users_id' => $this->user->getId(),
            'companies_id' => $order->companies_id,
            'currency' => $order->currency,
            'status' => PaymentStatusEnum::AUTHORIZED->value,
        ]);

        $response = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    message
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $data = $response->json('data.addPaymentToOrder');
        $this->assertEquals('error', $data['status']);
        $this->assertEquals('Order already has an authorized payment', $data['message']);
    }

    public function testAddPaymentBlockedWhenOrderHasProcessingPayment(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        // Create a processing payment directly in DB
        $order->payments()->create([
            'amount' => $order->getTotalAmount(),
            'payment_date' => date('Y-m-d'),
            'concept' => 'Test processing payment',
            'users_id' => $this->user->getId(),
            'companies_id' => $order->companies_id,
            'currency' => $order->currency,
            'status' => PaymentStatusEnum::PROCESSING->value,
        ]);

        $response = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    message
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $data = $response->json('data.addPaymentToOrder');
        $this->assertEquals('error', $data['status']);
        $this->assertEquals('Order has a payment currently being processed', $data['message']);
    }

    public function testCashPaymentAutoTransitionsToPaid(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $response = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    message
                    payment {
                        id
                        status
                    }
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $data = $response->json('data.addPaymentToOrder');
        $this->assertEquals('success', $data['status']);
        $this->assertEquals(PaymentStatusEnum::PAID->value, $data['payment']['status']);

        // Verify the order is marked as paid
        $order->refresh();
        $this->assertTrue($order->isPaid());
    }

    public function testPendingPaymentsAreForceDeletedOnNewPayment(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $paymentMethod = $this->addPaymentMethod($this->company, $this->getCardData());

        // Add a card payment (stays pending)
        $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    payment {
                        id
                    }
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_methods_id' => $paymentMethod['id'],
                'payment_method' => 'CARD',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $pendingPaymentCount = $order->payments()->pending()->count();
        $this->assertEquals(1, $pendingPaymentCount);

        // Add another card payment - previous pending should be force deleted
        $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    payment {
                        id
                    }
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_methods_id' => $paymentMethod['id'],
                'payment_method' => 'CARD',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        // Should still only have 1 pending payment (old one force deleted)
        $pendingPaymentCount = $order->payments()->pending()->count();
        $this->assertEquals(1, $pendingPaymentCount);

        // Verify old payment is truly gone (force deleted, not soft deleted)
        $totalPayments = Payments::where('payable_id', $order->id)
            ->where('payable_type', get_class($order))
            ->count();
        $this->assertEquals(1, $totalPayments);
    }

    public function testPaymentsQuery(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        // Create a payment
        $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                    payment {
                        id
                    }
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response = $this->graphQL('
            query payments {
                payments(first: 10) {
                    data {
                        id
                        uuid
                        amount
                        status
                        payment_method_type
                        created_at
                    }
                }
            }
        ', [], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $payments = $response->json('data.payments.data');
        $this->assertNotEmpty($payments);
    }

    public function testPaymentsQueryFilterByStatus(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        // Create a paid payment via cash
        $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    status
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response = $this->graphQL('
            query payments($status: Mixed!) {
                payments(
                    first: 10,
                    where: { column: STATUS, operator: EQ, value: $status }
                ) {
                    data {
                        id
                        status
                    }
                }
            }
        ', [
            'status' => PaymentStatusEnum::PAID->value,
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $response->assertSuccessful();
        $payments = $response->json('data.payments.data');
        $this->assertNotEmpty($payments);

        foreach ($payments as $payment) {
            $this->assertEquals(PaymentStatusEnum::PAID->value, $payment['status']);
        }
    }

    public function testPaymentMethodFieldIsPopulatedInDatabase(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        // Test cash payment
        $cashResponse = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    payment {
                        id
                    }
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_method' => 'CASH',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $cashPaymentId = $cashResponse->json('data.addPaymentToOrder.payment.id');
        $cashPayment = Payments::find($cashPaymentId);
        $this->assertEquals('cash', $cashPayment->payment_method);

        // Create another order for bank transfer test
        $order2 = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $bankResponse = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    payment {
                        id
                    }
                }
            }
        ', [
            'orderID' => $order2->id,
            'input' => [
                'payment_method' => 'BANK_TRANSFER',
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $bankPaymentId = $bankResponse->json('data.addPaymentToOrder.payment.id');
        $bankPayment = Payments::find($bankPaymentId);
        $this->assertEquals('bank_transfer', $bankPayment->payment_method);
    }

    public function testPaymentMethodDefaultsToCardWhenNotProvided(): void
    {
        $order = $this->createOrderFromCart(
            variantId: $this->variantId,
            quantity: 1,
            metadata: ['data' => []],
        );

        $paymentMethod = $this->addPaymentMethod($this->company, $this->getCardData());

        $response = $this->graphQL('
            mutation addPaymentToOrder($orderID: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $orderID, input: $input) {
                    payment {
                        id
                    }
                }
            }
        ', [
            'orderID' => $order->id,
            'input' => [
                'payment_methods_id' => $paymentMethod['id'],
                // Note: payment_method not provided, should default to 'card'
            ],
        ], [], [
            'X-Kanvas-Location' => $this->company->branch->uuid,
        ]);

        $paymentId = $response->json('data.addPaymentToOrder.payment.id');
        $payment = Payments::find($paymentId);
        $this->assertEquals('card', $payment->payment_method);
    }
}
