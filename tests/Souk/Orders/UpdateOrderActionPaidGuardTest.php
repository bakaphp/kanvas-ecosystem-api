<?php

declare(strict_types=1);

namespace Tests\Souk\Orders;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Souk\Orders\Actions\UpdateOrderAction;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Tests\TestCase;

final class UpdateOrderActionPaidGuardTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'commerce'];

    private Apps $kanvasApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
    }

    private function makeOrder(array $overrides = []): Order
    {
        $user = auth()->user();

        return Order::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create($overrides);
    }

    public function testUpdateFailsWithValidationExceptionWhenOrderIsPaid(): void
    {
        $user = auth()->user();
        $order = $this->makeOrder(['payment_status' => PaymentStatusEnum::PAID->value]);

        $this->expectException(ValidationException::class);

        new UpdateOrderAction(
            $order,
            ['fulfillment_status' => 'processing'],
            $user,
        )->execute();
    }

    public function testUpdateProceedsNormallyWhenOrderIsUnpaid(): void
    {
        $user = auth()->user();
        $order = $this->makeOrder();

        $result = new UpdateOrderAction(
            $order,
            ['fulfillment_status' => 'pending'],
            $user,
        )->disableWorkflow()->execute();

        $this->assertInstanceOf(Order::class, $result);
    }

    public function testValidationMessageIsCorrect(): void
    {
        $user = auth()->user();
        $order = $this->makeOrder(['payment_status' => PaymentStatusEnum::PAID->value]);

        try {
            new UpdateOrderAction(
                $order,
                ['fulfillment_status' => 'completed'],
                $user,
            )->execute();
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('order', $e->errors());
            $this->assertSame('paid_order_cannot_be_updated', $e->errors()['order'][0]);
        }
    }

    public function testAPaidOrderOfAnUpdatableTypeAcceptsItsProgressButNotWhatWasPaid(): void
    {
        $orderType = OrderTypes::updateOrCreate(
            ['name' => 'worked_after_payment', 'apps_id' => $this->kanvasApp->getId()],
            ['config' => [OrderTypes::UPDATABLE_AFTER_PAYMENT => true]]
        );
        $order = $this->makeOrder([
            'payment_status' => PaymentStatusEnum::PAID->value,
            'order_types_id' => $orderType->getId(),
        ]);

        new UpdateOrderAction(
            $order,
            ['metadata' => ['assistance_case' => ['cancel_order' => true]]],
            auth()->user(),
        )->disableWorkflow()->execute();

        $this->assertTrue($order->refresh()->metadata['assistance_case']['cancel_order']);

        foreach ([['items' => []], ['payment_status' => PaymentStatusEnum::PENDING->value]] as $refused) {
            try {
                new UpdateOrderAction($order, $refused, auth()->user())->disableWorkflow()->execute();
                $this->fail('A paid order accepted ' . key($refused));
            } catch (ValidationException $e) {
                $this->assertSame('paid_order_cannot_be_updated', $e->errors()['order'][0]);
            }
        }
    }
}
