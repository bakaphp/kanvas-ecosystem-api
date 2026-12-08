<?php

declare(strict_types=1);

namespace Tests\Souk\Payments;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Exceptions;
use Kanvas\Souk\Payments\Actions\LogPaymentEventAction;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureStepEnum;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Models\Payments;
use RuntimeException;
use Tests\Souk\Payments\Support\CreatesPayments;
use Tests\Souk\Payments\Support\FakeFailureClassifier;
use Tests\Souk\Payments\Support\ThrowingFailureClassifier;
use Tests\TestCase;

final class LogPaymentEventFailureClassificationTest extends TestCase
{
    use CreatesPayments;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'commerce'];

    public function testUnmappedProcessorWithFailureIsStoredAsUnknownUnclassified(): void
    {
        config(['payments.payment_failure_classifiers' => []]);
        $payment = $this->createPayment('unmapped');

        $this->log($payment, 'payment_error', new PaymentFailure(code: 'X'));

        $log = $this->lastLog($payment);
        $this->assertSame(PaymentFailureSourceEnum::UNKNOWN->value, $log->failure_source);
        $this->assertSame(PaymentFailureReasonEnum::UNCLASSIFIED->value, $log->failure_reason);
    }

    public function testMappedClassifierResultIsStored(): void
    {
        config(['payments.payment_failure_classifiers' => ['fake' => FakeFailureClassifier::class]]);
        $payment = $this->createPayment('fake');

        $this->log($payment, 'fake_failed', null);

        $log = $this->lastLog($payment);
        $this->assertSame(PaymentFailureSourceEnum::ISSUER->value, $log->failure_source);
        $this->assertSame(PaymentFailureStepEnum::AUTHORIZATION->value, $log->failure_step);
        $this->assertSame(PaymentFailureReasonEnum::INSUFFICIENT_FUNDS->value, $log->failure_reason);
    }

    public function testThrowingClassifierStillWritesTheRowAsUnknownUnclassified(): void
    {
        Exceptions::fake();
        config(['payments.payment_failure_classifiers' => ['boom' => ThrowingFailureClassifier::class]]);
        $payment = $this->createPayment('boom');

        $this->log($payment, 'boom_failed', new PaymentFailure(code: 'X'));

        $log = $this->lastLog($payment);
        $this->assertSame(PaymentFailureSourceEnum::UNKNOWN->value, $log->failure_source);
        $this->assertSame(PaymentFailureReasonEnum::UNCLASSIFIED->value, $log->failure_reason);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function testNonFailureEventWithoutFailureLeavesColumnsNull(): void
    {
        config(['payments.payment_failure_classifiers' => ['fake' => FakeFailureClassifier::class]]);
        $payment = $this->createPayment('fake');

        $this->log($payment, 'payment_initiated', null);

        $log = $this->lastLog($payment);
        $this->assertNull($log->failure_source);
        $this->assertNull($log->failure_step);
        $this->assertNull($log->failure_reason);
    }

    public function testUnmappedProcessorWithoutFailureLeavesColumnsNull(): void
    {
        config(['payments.payment_failure_classifiers' => []]);
        $payment = $this->createPayment('unmapped');

        $this->log($payment, 'payment_error', null);

        $log = $this->lastLog($payment);
        $this->assertNull($log->failure_source);
        $this->assertNull($log->failure_reason);
    }

    public function testMappedClassifierClassifiesFailureOnEventOutsideFailureEvents(): void
    {
        config(['payments.payment_failure_classifiers' => ['fake' => FakeFailureClassifier::class]]);
        $payment = $this->createPayment('fake');

        $this->log($payment, 'some_other_event', new PaymentFailure(code: 'X'));

        $log = $this->lastLog($payment);
        $this->assertSame(PaymentFailureSourceEnum::ISSUER->value, $log->failure_source);
        $this->assertSame(PaymentFailureReasonEnum::INSUFFICIENT_FUNDS->value, $log->failure_reason);
    }

    private function log(Payments $payment, string $event, ?PaymentFailure $failure): void
    {
        new LogPaymentEventAction()->execute(
            $payment,
            $event,
            [],
            $failure,
        );
    }

    private function lastLog(Payments $payment): PaymentLogs
    {
        return PaymentLogs::query()->where('payments_id', $payment->id)->latest('id')->firstOrFail();
    }
}
