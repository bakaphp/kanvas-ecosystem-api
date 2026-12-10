<?php

declare(strict_types=1);

namespace Tests\Souk\Payments;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Models\Payments;
use Tests\Souk\Payments\Support\CreatesPayments;
use Tests\TestCase;

final class ClassifyPaymentFailuresCommandTest extends TestCase
{
    use CreatesPayments;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'commerce'];

    public function testDryRunWritesNothing(): void
    {
        $payment = $this->createPayment();
        $log = $this->unclassifiedLog($payment, '3ds_authorize_declined', 'PROCESSOR_DECLINED', '51');

        $this->artisan('kanvas-souk:classify-payment-failures', ['--dry-run' => true])->assertSuccessful();

        $this->assertNull($log->fresh()->failure_source);
    }

    public function testClassifiesFailureLogsAndLeavesUpdatedAtUntouched(): void
    {
        $payment = $this->createPayment();
        $log = $this->unclassifiedLog($payment, '3ds_authorize_declined', 'PROCESSOR_DECLINED', '51');
        $other = $this->unclassifiedLog($payment, 'payment_initiated');
        $updatedAt = $log->fresh()->updated_at;

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $log = $log->fresh();
        $this->assertSame(PaymentFailureSourceEnum::ISSUER->value, $log->failure_source);
        $this->assertSame(PaymentFailureReasonEnum::INSUFFICIENT_FUNDS->value, $log->failure_reason);
        $this->assertSame('authorization', $log->failure_step);
        $this->assertEquals($updatedAt, $log->updated_at);
        $this->assertNull($other->fresh()->failure_source);
    }

    public function testFallsBackToMetadataForRowsWithoutErrorColumns(): void
    {
        $payment = $this->createPayment();
        $log = $this->unclassifiedLog($payment, 'payment_error', null, null, [
            'error_body' => ['data' => ['errorInformation' => ['reason' => 'EXPIRED_CARD']]],
        ]);

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $this->assertSame(PaymentFailureReasonEnum::EXPIRED_CARD->value, $log->fresh()->failure_reason);
    }

    public function testHistoryUsesTheThreeDsDetailAlreadyStoredInTheMetadata(): void
    {
        $payment = $this->createPayment();
        $log = $this->unclassifiedLog(
            $payment,
            'payment_authentication_failed',
            'CONSUMER_AUTHENTICATION_FAILED',
            null,
            ['three_ds' => ['veres_enrolled' => 'N']]
        );

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $log = $log->fresh();
        $this->assertSame(PaymentFailureSourceEnum::CARD_NETWORK->value, $log->failure_source);
        $this->assertSame('directory', $log->failure_step);
        $this->assertSame(PaymentFailureReasonEnum::CARD_NOT_ENROLLED->value, $log->failure_reason);
    }

    public function testProcessorIsResolvedFromTheLogMetadataWhenThePaymentHasNone(): void
    {
        $payment = $this->createPayment();
        $payment->forceFill(['processor' => null])->saveQuietly();
        $log = $this->unclassifiedLog($payment, '3ds_authorize_declined', 'PROCESSOR_DECLINED', '51', [
            'processor' => 'portal',
        ]);

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $this->assertSame(PaymentFailureReasonEnum::INSUFFICIENT_FUNDS->value, $log->fresh()->failure_reason);
    }

    public function testProcessorFallsBackToASoftDeletedPaymentMethod(): void
    {
        $paymentMethod = new PaymentMethods();
        $paymentMethod->apps_id = $this->createPayment()->apps_id;
        $paymentMethod->companies_id = static::$cachedUser->getCurrentCompany()->getId();
        $paymentMethod->users_id = static::$cachedUser->getId();
        $paymentMethod->stripe_card_id = 'tok_deleted';
        $paymentMethod->payment_ending_numbers = '1111';
        $paymentMethod->payment_methods_brand = 'visa';
        $paymentMethod->expiration_date = '12/29';
        $paymentMethod->processor = 'portal';
        $paymentMethod->is_deleted = 1;
        $paymentMethod->save();
        $payment = $this->createPayment();
        $payment->forceFill(['processor' => null, 'payment_methods_id' => $paymentMethod->id])->saveQuietly();
        $log = $this->unclassifiedLog($payment, '3ds_authorize_declined', 'PROCESSOR_DECLINED', '51');

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $this->assertSame(PaymentFailureReasonEnum::INSUFFICIENT_FUNDS->value, $log->fresh()->failure_reason);
    }

    public function testPaymentWithNoWayToResolveTheProcessorIsLeftUnclassified(): void
    {
        $payment = $this->createPayment();
        $payment->forceFill(['processor' => null])->saveQuietly();
        $log = $this->unclassifiedLog($payment, '3ds_authorize_declined', 'PROCESSOR_DECLINED', '51');

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $this->assertNull($log->fresh()->failure_source);
    }

    public function testReclassifyRerunsUnclassifiedRows(): void
    {
        $payment = $this->createPayment();
        $log = $this->unclassifiedLog($payment, '3ds_authorize_declined', 'PROCESSOR_DECLINED', '51');
        $log->forceFill([
            'failure_source' => PaymentFailureSourceEnum::UNKNOWN->value,
            'failure_reason' => PaymentFailureReasonEnum::UNCLASSIFIED->value,
        ])->saveQuietly();

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();
        $this->assertSame(PaymentFailureReasonEnum::UNCLASSIFIED->value, $log->fresh()->failure_reason);

        $this->artisan('kanvas-souk:classify-payment-failures', ['--reclassify' => true])->assertSuccessful();
        $this->assertSame(PaymentFailureReasonEnum::INSUFFICIENT_FUNDS->value, $log->fresh()->failure_reason);
    }

    public function testAnOldLogWithoutThreeDsDetailReadsItFromThePaymentEnrollment(): void
    {
        $payment = $this->createPayment();
        $payment->forceFill([
            'metadata' => [
                'data' => [],
                'enrollment_data' => [
                    'status' => 'AUTHENTICATION_SUCCESSFUL',
                    'consumerAuthenticationInformation' => ['veresEnrolled' => 'U', 'eci' => null],
                ],
            ],
        ])->saveQuietly();
        $log = $this->unclassifiedLog(
            $payment,
            'payment_authentication_failed',
            'CONSUMER_AUTHENTICATION_FAILED',
            null,
            ['enrollment_status' => 'AUTHENTICATION_SUCCESSFUL']
        );
        $log->forceFill([
            'failure_source' => PaymentFailureSourceEnum::PLATFORM->value,
            'failure_reason' => PaymentFailureReasonEnum::ECI_NOT_ACCEPTED->value,
        ])->saveQuietly();

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();
        $this->assertSame(PaymentFailureReasonEnum::ECI_NOT_ACCEPTED->value, $log->fresh()->failure_reason);

        $this->artisan('kanvas-souk:classify-payment-failures', ['--reclassify-all' => true])->assertSuccessful();

        $log = $log->fresh();
        $this->assertSame(PaymentFailureSourceEnum::CARD_NETWORK->value, $log->failure_source);
        $this->assertSame(PaymentFailureReasonEnum::DIRECTORY_UNAVAILABLE->value, $log->failure_reason);
    }

    public function testAGenericGatewayCodeIsReplacedByTheReasonInTheErrorBody(): void
    {
        $payment = $this->createPayment();
        $payment->forceFill([
            'metadata' => [
                'data' => [],
                'echopay_error' => ['data' => ['reason' => 'INVALID_ACCOUNT']],
                'echopay_error_message' => 'Cannot setup payer',
            ],
        ])->saveQuietly();
        $log = $this->unclassifiedLog(
            $payment,
            'payment_error',
            'EchoPayException',
            null,
            ['stage' => 'setup']
        );

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $log = $log->fresh();
        $this->assertSame(PaymentFailureSourceEnum::ISSUER->value, $log->failure_source);
        $this->assertSame(PaymentFailureReasonEnum::INVALID_CARD_DATA->value, $log->failure_reason);
    }

    public function testAnEnrollmentFailureReadsTheReasonStoredOnThePayment(): void
    {
        $payment = $this->createPayment();
        $payment->forceFill([
            'metadata' => [
                'data' => [],
                'echopay_error' => ['data' => ['reason' => 'INVALID_DATA']],
                'echopay_error_message' => 'Cannot enroll payer',
            ],
        ])->saveQuietly();
        $log = $this->unclassifiedLog(
            $payment,
            'payment_error',
            'EchoPayException',
            null,
            ['stage' => 'enrollment', 'error' => 'Cannot enroll payer']
        );

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $log = $log->fresh();
        $this->assertSame(PaymentFailureSourceEnum::PLATFORM->value, $log->failure_source);
        $this->assertSame(PaymentFailureReasonEnum::PLATFORM_ERROR->value, $log->failure_reason);
    }

    public function testThePaymentEnrollmentNeverShadowsARiskDecisionLog(): void
    {
        $payment = $this->createPayment();
        $payment->forceFill([
            'metadata' => [
                'data' => [],
                'enrollment_data' => ['status' => 'PENDING_AUTHENTICATION'],
            ],
        ])->saveQuietly();
        $log = $this->unclassifiedLog(
            $payment,
            '3ds_authorize_declined',
            'UNLISTED_REASON',
            null,
            ['status' => 'AUTHORIZED_RISK_DECLINED']
        );

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $this->assertSame(PaymentFailureReasonEnum::HELD_FOR_REVIEW->value, $log->fresh()->failure_reason);
    }

    public function testRecoversTheLogOfASetupFailureThatOnlyLeftTheErrorOnThePayment(): void
    {
        $payment = $this->setupFailure('Internal server error');
        $this->unclassifiedLog($payment, 'payment_initiated');

        $this->artisan('kanvas-souk:classify-payment-failures', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($this->recoveredLog($payment));

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $log = $this->recoveredLog($payment);
        $this->assertSame('Internal server error', $log->error_message);
        $this->assertSame(PaymentFailureSourceEnum::GATEWAY->value, $log->failure_source);
        $this->assertSame(PaymentFailureReasonEnum::GATEWAY_ERROR->value, $log->failure_reason);
        $this->assertSame('setup', $log->failure_step);

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();
        $this->assertSame(
            1,
            PaymentLogs::where('payments_id', $payment->id)->where('event_type', 'payment_error')->count()
        );
    }

    public function testLeavesASetupFailureAloneWhenThePaymentAlreadyHasAFailureLog(): void
    {
        $payment = $this->setupFailure('Internal server error');
        $this->unclassifiedLog($payment, 'payment_initiated');
        $this->unclassifiedLog(
            $payment,
            '3ds_authorize_declined',
            'PROCESSOR_DECLINED',
            '51'
        );

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $this->assertNull($this->recoveredLog($payment));
    }

    public function testLeavesAFailedPaymentWithoutAStoredErrorAlone(): void
    {
        $payment = $this->createPayment();
        $this->unclassifiedLog($payment, 'payment_initiated');

        $this->artisan('kanvas-souk:classify-payment-failures')->assertSuccessful();

        $this->assertNull($this->recoveredLog($payment));
    }

    private function setupFailure(string $message): Payments
    {
        $payment = $this->createPayment();
        $payment->forceFill([
            'metadata' => [
                'data' => [],
                'echopay_error' => ['message' => $message],
                'echopay_error_message' => $message,
                'echopay_error_timestamp' => '2026-11-24T01:40:55+00:00',
            ],
        ])->saveQuietly();

        return $payment;
    }

    private function recoveredLog(Payments $payment): ?PaymentLogs
    {
        return PaymentLogs::where('payments_id', $payment->id)->where('event_type', 'payment_error')->first();
    }

    private function unclassifiedLog(
        Payments $payment,
        string $event,
        ?string $code = null,
        ?string $iso = null,
        array $metadata = []
    ): PaymentLogs {
        return PaymentLogs::create([
            'payments_id' => $payment->id,
            'apps_id' => $payment->apps_id,
            'companies_id' => $payment->companies_id,
            'users_id' => $payment->users_id,
            'payment_methods_id' => 0,
            'payable_id' => 0,
            'payable_type' => Order::class,
            'status' => $event,
            'event_type' => $event,
            'error_code' => $code,
            'processor_response_code' => $iso,
            'metadata' => $metadata,
        ]);
    }
}
