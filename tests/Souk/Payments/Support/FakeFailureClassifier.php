<?php

declare(strict_types=1);

namespace Tests\Souk\Payments\Support;

use Kanvas\Souk\Payments\Contracts\ClassifiesPaymentFailures;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureStepEnum;
use Kanvas\Souk\Payments\Models\Payments;

class FakeFailureClassifier implements ClassifiesPaymentFailures
{
    public function failureEvents(): array
    {
        return ['fake_failed'];
    }

    public function classify(
        Payments $payment,
        string $event,
        array $context,
        ?PaymentFailure $failure
    ): PaymentFailureClassification {
        return new PaymentFailureClassification(
            PaymentFailureSourceEnum::ISSUER,
            PaymentFailureReasonEnum::INSUFFICIENT_FUNDS,
            PaymentFailureStepEnum::AUTHORIZATION,
        );
    }
}
