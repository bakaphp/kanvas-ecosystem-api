<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Contracts;

use Kanvas\Souk\Payments\DataTransferObject\PaymentFailure;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\Models\Payments;

interface ClassifiesPaymentFailures
{
    public const string CLASSIFYING_LOG_ID_KEY = '_classifying_log_id';

    public function failureEvents(): array;

    public function classify(
        Payments $payment,
        string $event,
        array $context,
        ?PaymentFailure $failure
    ): PaymentFailureClassification;
}
