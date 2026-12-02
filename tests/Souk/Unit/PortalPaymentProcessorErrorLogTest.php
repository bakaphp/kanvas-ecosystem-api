<?php

declare(strict_types=1);

namespace Tests\Souk\Unit;

use Kanvas\Connectors\EchoPay\DataTransferObject\MerchantDetail;
use Kanvas\Connectors\EchoPay\Exceptions\EchoPayException;
use Kanvas\Connectors\EchoPay\Services\EchoPayService;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Actions\LogPaymentEventAction;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\Souk\Payments\Providers\PortalPaymentProcessor;
use Mockery;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCaseUnit;
use Throwable;

final class PortalPaymentProcessorErrorLogTest extends TestCaseUnit
{
    public function testReasonIsReadFromTheWrappedGatewayBody(): void
    {
        $exception = $this->decline(['errorInformation' => ['reason' => 'INSUFFICIENT_FUND']]);

        $this->assertSame('INSUFFICIENT_FUND', $exception->getReason());
    }

    public function testReasonIsReadFromAnUnwrappedGatewayBody(): void
    {
        $errorBody = ['errorInformation' => ['reason' => 'INVALID_ACCOUNT']];
        $exception = new EchoPayException(message: 'Payment not approved', code: 400, errorBody: $errorBody);

        $this->assertSame('INVALID_ACCOUNT', $exception->getReason());
    }

    public function testReasonIsNullWithoutErrorInformation(): void
    {
        $this->assertNull(new EchoPayException('Gateway timeout', 0)->getReason());
    }

    public function testDeclineLogsTheGatewayFieldsAsSent(): void
    {
        $exception = $this->decline([
            'errorInformation' => ['reason' => 'INSUFFICIENT_FUND', 'message' => 'Decline - Insufficient funds in the account.'],
            'processorInformation' => ['responseCode' => '51'],
            'paymentInsightsInformation' => ['responseInsights' => ['category' => 'ISSUER_CANNOT_APPROVE_AT_THIS_TIME']],
        ]);

        $this->assertPaymentErrorLogged($exception, new PaymentFailure(
            code: 'INSUFFICIENT_FUND',
            message: 'Decline - Insufficient funds in the account.',
            processorResponseCode: '51',
            responseInsight: 'ISSUER_CANNOT_APPROVE_AT_THIS_TIME',
        ));
    }

    public function testGatewayFailureWithoutBodyKeepsTheExceptionDetails(): void
    {
        $this->assertPaymentErrorLogged(
            new EchoPayException('Gateway timeout', 0),
            new PaymentFailure(code: 'EchoPayException', message: 'Gateway timeout')
        );
    }

    public function testResolvedMessageOverridesTheExceptionMessage(): void
    {
        $this->assertPaymentErrorLogged(
            new RuntimeException('Client error: 400'),
            new PaymentFailure(code: 'RuntimeException', message: 'Invalid card number'),
            'Invalid card number'
        );
    }

    public function testFailedPayerSetupIsLoggedAndRethrown(): void
    {
        $order = new Order();
        $order->id = 122;
        $payment = new Payments();
        $payment->amount = 1000;
        $payment->setRelation('order', $order);
        $payment->setRelation('paymentMethod', new PaymentMethods(['stripe_card_id' => 'card-token']));

        $action = Mockery::mock(LogPaymentEventAction::class);
        $action->shouldReceive('execute')->once()->with($payment, 'payment_initiated', Mockery::any(), null, null);
        $action->shouldReceive('execute')
            ->once()
            ->with(
                $payment,
                'payment_error',
                ['order_id' => 122, 'amount' => 1000, 'stage' => 'setup', 'error' => 'Payment not approved'],
                Mockery::on(fn (PaymentFailure $failure) => $failure->code === 'INVALID_ACCOUNT'),
                null
            );
        $this->app->instance(LogPaymentEventAction::class, $action);

        $exception = $this->decline(['errorInformation' => ['reason' => 'INVALID_ACCOUNT']]);
        $client = Mockery::mock(EchoPayService::class);
        $client->shouldReceive('setupPayer')->once()->andThrow($exception);

        $processor = Mockery::mock(PortalPaymentProcessor::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $processor->shouldReceive('setupMerchantAuthentication')->andReturn(Mockery::mock(MerchantDetail::class));
        $property = new ReflectionClass(PortalPaymentProcessor::class)->getProperty('client');
        $property->setValue($processor, $client);

        $this->expectExceptionObject($exception);

        $processor->startPaymentIntent($payment);
    }

    private function decline(array $data): EchoPayException
    {
        return new EchoPayException(message: 'Payment not approved', code: 400, errorBody: ['data' => $data]);
    }

    private function assertPaymentErrorLogged(Throwable $exception, PaymentFailure $expected, ?string $resolvedMessage = null): void
    {
        $payment = new Payments();
        $context = ['order_id' => 1];

        $action = Mockery::mock(LogPaymentEventAction::class);
        $action->shouldReceive('execute')
            ->once()
            ->with(
                $payment,
                'payment_error',
                $context,
                Mockery::on(fn (PaymentFailure $failure) => $failure == $expected),
                null
            );
        $this->app->instance(LogPaymentEventAction::class, $action);

        $processor = new ReflectionClass(PortalPaymentProcessor::class)->newInstanceWithoutConstructor();
        new ReflectionMethod($processor, 'logPaymentError')
            ->invoke($processor, $payment, $exception, $context, $resolvedMessage);
    }
}
