<?php

declare(strict_types=1);

namespace Tests\Souk\Payments\Support;

use Kanvas\Souk\Payments\Contracts\ClassifiesPaymentFailures;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\Models\Payments;
use RuntimeException;

class ThrowingFailureClassifier implements ClassifiesPaymentFailures
{
    public function failureEvents(): array
    {
        return ['boom_failed'];
    }

    public function classify(
        Payments $payment,
        string $event,
        array $context,
        ?PaymentFailure $failure
    ): PaymentFailureClassification {
        throw new RuntimeException('classifier exploded');
    }
}
