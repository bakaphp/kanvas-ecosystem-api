<?php

declare(strict_types=1);

namespace Tests\Connectors\Azul;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Azul\DataTransferObject\AzulPaymentResponse;
use Kanvas\Connectors\Azul\Enums\ConfigurationEnum;
use Kanvas\Connectors\Azul\Services\AzulService;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Infrastructure\Processors\Azul\AzulProcessor;
use Kanvas\Souk\Payments\Models\PaymentMethods;
use Kanvas\Souk\Payments\Models\Payments;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

final class AzulThreeDSHoldTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testFinalizeLeavesAHeldPaymentAuthorizedSoItCanBeCapturedOrVoided(): void
    {
        $payment = $this->challengePayment(['three_ds_use_hold' => true]);
        $payment->shouldNotReceive('markAsPaid');

        $result = $this->processor()->finalizeChallenge($payment, $this->order());

        $this->assertTrue($result->success);
        $this->assertSame(PaymentStatusEnum::AUTHORIZED->value, $result->status);
        $this->assertSame(PaymentStatusEnum::AUTHORIZED->value, $payment->status);
        $this->assertSame('AUTH-1', $payment->authorization_code);
    }

    public function testAHeldThreeDSApprovalKeepsTheTransactionDataTheInsurerReportNeeds(): void
    {
        $service = Mockery::mock(AzulService::class);
        $service->shouldReceive('processThreeDSMethod')->andReturn(new AzulPaymentResponse(
            authorizationCode: 'OK3560',
            azulOrderId: '44970240',
            dateTime: '20261217095455',
            isoCode: '00',
            lotNumber: '12',
            rrn: '2026121709545944970240',
            responseCode: 'ISO8583',
            responseMessage: 'APROBADA',
            ticket: '1',
            maskedCardNumber: '411111******0117',
        ));
        $payment = $this->challengePayment(['three_ds_use_hold' => true]);

        $this->processorWith($service)->finalizeChallenge($payment, $this->order());

        $this->assertSame('ISO8583', $payment->getMetadata('response_code'));
        $this->assertSame('00', $payment->getMetadata('iso_code'));
        $this->assertSame('2026121709545944970240', $payment->getMetadata('rrn'));
        $this->assertSame('12', $payment->getMetadata('lot_number'));
        $this->assertSame('20261217095455', $payment->getMetadata('datetime'));
        $this->assertSame('411111******0117', $payment->getMetadata('masked_card_number'));
    }

    public function testFinalizeMarksAnUnheldPaymentPaid(): void
    {
        $payment = $this->challengePayment([]);
        $payment->shouldReceive('markAsPaid')->once();

        $result = $this->processor()->finalizeChallenge($payment, $this->order());

        $this->assertTrue($result->success);
        $this->assertSame(PaymentStatusEnum::PAID->value, $result->status);
        $this->assertSame('AUTH-1', $payment->authorization_code);
    }

    public function testChallengeHoldPrefersTheCallContextThenThePaymentFlagThenTheAppDefault(): void
    {
        $app = app(Apps::class);
        $app->set(ConfigurationEnum::AZUL_USE_HOLD->value, '1');

        $payment = new Payments();
        $this->assertTrue($this->resolveHold($payment, []));
        $this->assertFalse($this->resolveHold($payment, ['use_hold' => false]));

        $payment->metadata = ['use_hold' => false];
        $this->assertFalse($this->resolveHold($payment, []));
        $this->assertTrue($this->resolveHold($payment, ['use_hold' => true]));

        $app->set(ConfigurationEnum::AZUL_USE_HOLD->value, '0');
        $payment->metadata = ['use_hold' => true];
        $this->assertTrue($this->resolveHold($payment, []));
    }

    public function testTheOrderTypeForcesHoldOverTheCallerAndTheAppDefault(): void
    {
        app(Apps::class)->set(ConfigurationEnum::AZUL_USE_HOLD->value, '0');

        $order = $this->order();
        $order->setRelation('orderType', $this->holdOrderType());
        $payment = new Payments();
        $payment->metadata = ['use_hold' => false];

        $this->assertTrue($this->resolveHold($payment, ['use_hold' => false], $order));
    }

    public function testAuthorizeHoldsWhenTheOrderTypeForcesItEvenIfTheCallerAsksForASale(): void
    {
        $payment = $this->authorizablePayment();
        $payment->shouldNotReceive('markAsPaid');
        $service = Mockery::mock(AzulService::class);
        $service->shouldReceive('hold')->once()->andReturn($this->approvedResponse());
        $service->shouldNotReceive('sale');
        $order = $this->dopOrder();
        $order->setRelation('orderType', $this->holdOrderType());

        $result = $this->processorWith($service)->authorize($payment, $order, ['use_hold' => false]);

        $this->assertSame(PaymentStatusEnum::AUTHORIZED, $result->paymentStatus);
    }

    public function testAuthorizeWithHoldLeavesThePaymentAuthorized(): void
    {
        $payment = $this->authorizablePayment();
        $payment->shouldNotReceive('markAsPaid');
        $service = Mockery::mock(AzulService::class);
        $service->shouldReceive('hold')->once()->andReturn($this->approvedResponse());
        $service->shouldNotReceive('sale');

        $result = $this->processorWith($service)->authorize($payment, $this->dopOrder(), ['use_hold' => true]);

        $this->assertTrue($result->success);
        $this->assertSame(PaymentStatusEnum::AUTHORIZED, $result->paymentStatus);
        $this->assertSame(PaymentStatusEnum::AUTHORIZED->value, $payment->status);
    }

    public function testAuthorizeWithoutHoldMarksThePaymentPaid(): void
    {
        $payment = $this->authorizablePayment();
        $payment->shouldReceive('markAsPaid')->once();
        $service = Mockery::mock(AzulService::class);
        $service->shouldReceive('sale')->once()->andReturn($this->approvedResponse());
        $service->shouldNotReceive('hold');

        $result = $this->processorWith($service)->authorize($payment, $this->dopOrder(), ['use_hold' => false]);

        $this->assertTrue($result->success);
        $this->assertSame(PaymentStatusEnum::PAID, $result->paymentStatus);
    }

    private function resolveHold(Payments $payment, array $context, ?Order $order = null): bool
    {
        $method = new ReflectionMethod(AzulProcessor::class, 'resolveHold');

        return $method->invoke($this->processor(), $payment, $order ?? $this->order(), $context);
    }

    private function holdOrderType(): OrderTypes
    {
        $type = new OrderTypes();
        $type->config = [OrderTypes::PROCESSOR_USE_HOLD => true];

        return $type;
    }

    private function processor(): AzulProcessor
    {
        $service = Mockery::mock(AzulService::class);
        $service->shouldReceive('processThreeDSMethod')->andReturn(new AzulPaymentResponse(
            azulOrderId: 'AZ-1',
            isoCode: '00',
            responseMessage: 'APROBADA',
            authorizationCode: 'AUTH-1',
            ticket: 'T-1',
        ));

        return new AzulProcessor(app(Apps::class), Companies::first(), $service);
    }

    private function order(): Order
    {
        $order = Mockery::mock(Order::class)->makePartial();
        $order->id = 1;

        return $order;
    }

    private function processorWith(AzulService $service): AzulProcessor
    {
        return new AzulProcessor(app(Apps::class), Companies::first(), $service);
    }

    private function approvedResponse(): AzulPaymentResponse
    {
        return new AzulPaymentResponse(
            azulOrderId: 'AZ-1',
            isoCode: '00',
            responseMessage: 'APROBADA',
            ticket: 'T-1',
        );
    }

    private function dopOrder(): Order
    {
        $order = Mockery::mock(Order::class)->makePartial();
        $order->id = 1;
        $order->currency = 'DOP';
        $order->order_number = 'ORD-1';
        $order->shouldReceive('set')->andReturn(new AppsCustomFields());
        $order->shouldReceive('getTotalDueAmount')->andReturn(100.0);

        return $order;
    }

    private function authorizablePayment(): Payments
    {
        $paymentMethod = Mockery::mock(PaymentMethods::class)->makePartial();
        $paymentMethod->shouldReceive('getMetadata')->andReturn('vault-token');
        $paymentMethod->shouldReceive('save')->andReturn(true);

        $payment = Mockery::mock(Payments::class)->makePartial();
        $payment->status = PaymentStatusEnum::PROCESSING->value;
        $payment->setRelation('paymentMethod', $paymentMethod);
        $payment->shouldReceive('save')->andReturn(true);
        $payment->shouldReceive('addLog')->andReturn(null);

        return $payment;
    }

    private function challengePayment(array $data): Payments
    {
        $payment = Mockery::mock(Payments::class)->makePartial();
        $payment->payment_intent_id = 'AZ-1';
        $payment->status = PaymentStatusEnum::PENDING_AUTHORIZATION->value;
        $payment->metadata = ['data' => [...$data, '3ds_pa_res' => 'cres']];
        $payment->shouldReceive('save')->andReturn(true);
        $payment->shouldReceive('addLog')->andReturn(null);

        return $payment;
    }
}
