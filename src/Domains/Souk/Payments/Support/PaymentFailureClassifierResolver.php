<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Support;

use Baka\Support\AllowedClass;
use Kanvas\Souk\Payments\Contracts\ClassifiesPaymentFailures;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\Models\Payments;

class PaymentFailureClassifierResolver
{
    public function resolve(?string $processor): ?ClassifiesPaymentFailures
    {
        if ($processor === null || $processor === '') {
            return null;
        }

        $class = AllowedClass::resolve(
            config('payments.payment_failure_classifiers.' . $processor),
            ClassifiesPaymentFailures::class
        );

        return $class === null ? null : app($class);
    }

    public function classifyEvent(
        Payments $payment,
        string $event,
        array $context,
        ?PaymentFailure $failure
    ): ?PaymentFailureClassification {
        $classifier = $this->resolve($payment->processor);

        if ($classifier === null) {
            return $failure === null ? null : PaymentFailureClassification::unclassified();
        }

        if ($failure === null && ! in_array($event, $classifier->failureEvents(), true)) {
            return null;
        }

        return $classifier->classify(
            $payment,
            $event,
            $context,
            $failure
        );
    }
}
