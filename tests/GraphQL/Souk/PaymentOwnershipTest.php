<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Enums\AppEnums;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\Actions\SyncOrderProvidersAction;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderStatus;
use Kanvas\Souk\Orders\Models\OrderStatusTransitions;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\DataProvider;
use Silber\Bouncer\BouncerFacade as Bouncer;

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

    public function tearDown(): void
    {
        $this->apps->del('ALLOW_USERS_UPDATE_ORDERS');
        $this->apps->del(ConfigurationEnum::PAYMENT_OPERATIONS_REQUIRE_USER->value);

        parent::tearDown();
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

    #[DataProvider('paymentsOfAnotherUser')]
    public function testACustomerReachesOnlyTheirPayments(string $status, bool $withCard, bool $reachable): void
    {
        $owner = auth()->user();
        $order = $this->unpaidOrder();
        $payment = $this->paymentOn($order, $status, $withCard ? $this->cardOf($owner) : null);
        $customer = $this->customerOf($order->company);

        $this->assertSame($reachable, $this->reaches($payment, $customer));
        $this->assertTrue($this->reaches($payment, $owner));

        $payment->update(['users_id' => $customer->getId()]);
        $this->assertSame(! $withCard, $this->reaches($payment, $customer));
    }

    public static function paymentsOfAnotherUser(): array
    {
        return [
            'paid' => [PaymentStatusEnum::PAID->value, false, false],
            'authorized' => [PaymentStatusEnum::AUTHORIZED->value, false, false],
            'pending with a saved card' => [PaymentStatusEnum::PENDING->value, true, false],
            'pending without a card' => [PaymentStatusEnum::PENDING->value, false, true],
        ];
    }

    public function testACustomerListsOnlyTheirPayments(): void
    {
        $order = $this->unpaidOrder();
        $payment = $this->paymentOn($order, PaymentStatusEnum::PAID->value);
        $this->assertContains((string) $payment->getId(), $this->listedPayments($order));

        $customer = $this->customerOf($order->company);
        $this->actingAs($customer, 'api');
        $this->assertSame([], $this->listedPayments($order));

        $payment->update(['users_id' => $customer->getId()]);
        $this->assertSame([(string) $payment->getId()], $this->listedPayments($order));

        $payment->update(['users_id' => $order->users_id]);
        $order->updateQuietly(['users_id' => $customer->getId()]);
        $this->assertSame([(string) $payment->getId()], $this->listedPayments($order));

        $order->updateQuietly(['users_id' => $payment->users_id]);
        Bouncer::allow($customer)->to('order-reports');
        Bouncer::refreshFor($customer);
        $this->assertSame([(string) $payment->getId()], $this->listedPayments($order));
    }

    public function testVerifyingAPaymentWithoutAProcessorIsAnError(): void
    {
        $order = $this->unpaidOrder();
        $payment = $this->paymentOn($order, PaymentStatusEnum::PAID->value);

        $response = $this->graphQL(
            'mutation ($id: ID) { verifyPayment(paymentId: $id) { status message } }',
            ['id' => $payment->getId()],
            [],
            $this->locationHeaders()
        );

        $this->assertSame('error', $response->json('data.verifyPayment.status'), (string) $response->getContent());
    }

    #[DataProvider('waysToMarkAsPaid')]
    public function testAnOrderIsMarkedPaidOnlyWithAPayment(string $mutation): void
    {
        $order = $this->unpaidOrder();
        $this->placeInFlow($order, 'paid');
        $customer = $this->customerOf($order->company);
        $order->updateQuietly(['users_id' => $customer->getId()]);
        $this->apps->set('ALLOW_USERS_UPDATE_ORDERS', 1);
        $this->actingAs($customer, 'api');

        $response = $this->graphQL($mutation, ['id' => $order->getId()]);

        $this->assertStringContainsString(
            'no payment that covers',
            (string) $response->json('errors.0.message'),
            (string) $response->getContent()
        );
        $this->assertNotSame(PaymentStatusEnum::PAID->value, $order->fresh()->payment_status);
    }

    public static function waysToMarkAsPaid(): array
    {
        return [
            'transition' => [
                'mutation ($id: ID!) {
                    transitionOrderStatus(input: { order_id: $id, status_slug: "paid" }) { status }
                }',
            ],
            'payment status' => [
                'mutation ($id: ID!) { updateOrder(id: $id, input: { payment_status: "paid" }) { message } }',
            ],
        ];
    }

    public function testOnlyTheOwnerOrStaffMovesAnOrder(): void
    {
        $order = $this->unpaidOrder();
        $this->placeInFlow($order, 'processing');
        $customer = $this->customerOf($order->company);
        $this->actingAs($customer, 'api');

        $response = $this->transition($order, 'processing');

        $this->assertSame('Order not found', $response->json('errors.0.message'), (string) $response->getContent());
        $this->assertSame('pending', $order->fresh()->orderStatus->slug);

        $order->updateQuietly(['users_id' => $customer->getId()]);
        $response = $this->transition($order, 'processing');

        $this->assertSame('processing', $order->fresh()->orderStatus->slug, (string) $response->getContent());
    }

    public function testPayingTheOrderOfAnotherUserStillMarksItPaid(): void
    {
        $order = $this->unpaidOrder();
        $this->placeInFlow($order, 'paid');
        $customer = $this->customerOf($order->company);
        $this->actingAs($customer, 'api');

        $response = $this->addPayment($order, $this->cardOf($customer));
        $this->assertSame('success', $response->json('data.addPaymentToOrder.status'), (string) $response->getContent());

        $payment = $order->payments()->firstOrFail();
        $this->assertSame($customer->getId(), (int) $payment->users_id);
        $payment->markAsPaid();

        $order = $order->fresh();
        $this->assertNotSame($customer->getId(), (int) $order->users_id);
        $this->assertSame('paid', $order->orderStatus->slug);
        $this->assertSame(PaymentStatusEnum::PAID->value, $order->payment_status);
    }

    #[DataProvider('paymentOperations')]
    public function testAKeyAloneCannotOperatePaymentsWhenAUserIsRequired(string $operation): void
    {
        $order = $this->unpaidOrder();
        $payment = $this->paymentOn($order, PaymentStatusEnum::PAID->value);
        $key = [AppEnums::KANVAS_APP_KEY_HEADER->getValue() => $this->apps->keys()->firstOrFail()->client_secret_id];
        $message = fn (array $headers): string => (string) $this->graphQL(
            "mutation (\$id: ID!) { {$operation}(paymentId: \$id) { status message } }",
            ['id' => $payment->getId()],
            [],
            [...$this->locationHeaders(), ...$headers]
        )->json("data.{$operation}.message");

        $this->apps->set(ConfigurationEnum::PAYMENT_OPERATIONS_REQUIRE_USER->value, 1);
        $this->assertStringNotContainsString('Only administrators', $message([]));
        $this->assertStringContainsString('Only administrators', $message($key));

        $this->apps->set(ConfigurationEnum::PAYMENT_OPERATIONS_REQUIRE_USER->value, 0);
        $this->assertStringNotContainsString('Only administrators', $message($key));
    }

    public static function paymentOperations(): array
    {
        return [
            'refund' => ['refundPayment'],
            'capture' => ['capturePayment'],
            'void' => ['voidPayment'],
            'reverse' => ['reversePayment'],
        ];
    }

    public function testABuyerIsNotTheProviderOfTheirOwnOrder(): void
    {
        $order = $this->unpaidOrder();
        $buyer = $this->createUser();
        $company = $buyer->getCurrentCompany();
        Bouncer::sync($buyer)->roles([RolesEnums::USER->value]);
        Bouncer::refreshFor($buyer);
        $buyer->set(Companies::cacheKey(), $company->getId());
        app()->offsetUnset(CompaniesBranches::class);
        $order->updateQuietly([
            'users_id' => $buyer->getId(),
            'metadata' => ['data' => ['user_company_id' => $company->getId()]],
        ]);
        new SyncOrderProvidersAction($order)->execute();

        $this->assertSame([$company->getId()], $order->providerCompanies()->pluck('company_id')->all());
        $this->assertFalse($order->acceptsOfflinePaymentFrom($buyer));

        $order->items()->firstOrFail()->variant->product->updateQuietly(['companies_id' => $company->getId()]);
        $this->assertTrue($order->fresh()->acceptsOfflinePaymentFrom($buyer));
    }

    private function listedPayments(Order $order): array
    {
        $response = $this->graphQL(
            'query ($id: Mixed) { payments(where: { column: PAYABLE_ID, operator: EQ, value: $id }) { data { id } } }',
            ['id' => $order->getId()]
        );

        $payments = $response->json('data.payments.data');
        $this->assertIsArray($payments, (string) $response->getContent());

        return array_column($payments, 'id');
    }

    private function paymentOn(Order $order, string $status, ?PaymentMethods $card = null): Payments
    {
        return $order->payments()->create([
            'apps_id' => $order->apps_id,
            'companies_id' => $order->companies_id,
            'users_id' => auth()->user()->getId(),
            'payment_methods_id' => $card?->getId(),
            'amount' => 10,
            'currency' => 'USD',
            'payment_date' => now(),
            'concept' => 'test',
            'status' => $status,
        ]);
    }

    private function transition(Order $order, string $status): TestResponse
    {
        return $this->graphQL(
            'mutation ($input: TransitionOrderStatusInput!) { transitionOrderStatus(input: $input) { status } }',
            ['input' => ['order_id' => $order->getId(), 'status_slug' => $status]]
        );
    }

    private function placeInFlow(Order $order, string $next): void
    {
        $orderType = OrderTypes::firstOrCreate(
            ['apps_id' => $this->apps->getId(), 'name' => 'payment-ownership'],
            ['companies_id' => 0]
        );
        $pending = $this->orderStatus($orderType, 'pending');
        OrderStatusTransitions::firstOrCreate([
            'order_types_id' => $orderType->getId(),
            'apps_id' => $this->apps->getId(),
            'from_status_id' => $pending->getId(),
            'to_status_id' => $this->orderStatus($orderType, $next)->getId(),
        ], ['name' => $next]);
        $order->updateQuietly([
            'order_types_id' => $orderType->getId(),
            'order_status_id' => $pending->getId(),
        ]);
    }

    private function orderStatus(OrderTypes $orderType, string $slug): OrderStatus
    {
        return OrderStatus::firstOrCreate(
            ['apps_id' => $this->apps->getId(), 'order_types_id' => $orderType->getId(), 'slug' => $slug],
            ['name' => $slug]
        );
    }

    private function customerOf(Companies $company): Users
    {
        $customer = $this->createUser();
        $company->associateUser($customer, true, $company->defaultBranch);
        Bouncer::sync($customer)->roles([RolesEnums::USER->value]);
        Bouncer::refreshFor($customer);
        $customer->set(Companies::cacheKey(), $company->getId());
        app()->offsetUnset(CompaniesBranches::class);
        $this->assertSame($company->getId(), $customer->currentCompanyId());
        $this->assertFalse($customer->isAdmin());

        return $customer;
    }

    private function reaches(Payments $payment, Users $user): bool
    {
        try {
            return Payments::getForShopper($payment->getId(), $user, $this->apps)->is($payment);
        } catch (ModelNotFoundException) {
            return false;
        }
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
