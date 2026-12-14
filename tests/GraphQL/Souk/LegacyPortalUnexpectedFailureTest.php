<?php

declare(strict_types=1);

namespace Tests\GraphQL\Souk;

use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureStepEnum;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Models\Payments;

final class LegacyPortalUnexpectedFailureTest extends PortalMockFlowCase
{
    public function testAnUnexpectedErrorCompletingDeviceDataIsLoggedAndReported(): void
    {
        $reported = $this->collectReportedExceptions();
        [$paymentId, $orderId] = $this->createPortalPaymentOnFreshOrder();

        $response = $this->graphQL('
            mutation ($orderId: ID!) {
                completeDeviceData(orderId: $orderId) {
                    status
                }
            }
        ', ['orderId' => $orderId]);

        $this->assertSame('error', $response->json('data.completeDeviceData.status'));
        $this->assertSame(PaymentStatusEnum::FAILED->value, Payments::find($paymentId)->status);
        $this->assertNotEmpty($reported);

        $log = PaymentLogs::query()
            ->where('payments_id', $paymentId)
            ->where('event_type', 'payment_error')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame(PaymentFailureSourceEnum::PLATFORM->value, $log->failure_source);
        $this->assertSame(PaymentFailureReasonEnum::PLATFORM_ERROR->value, $log->failure_reason);
        $this->assertSame(PaymentFailureStepEnum::DIRECTORY->value, $log->failure_step);
    }
}
