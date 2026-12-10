<?php

declare(strict_types=1);

namespace App\GraphQL\Souk\Queries\Payments;

use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\PaymentLogs;
use Kanvas\Souk\Payments\Models\Payments;

class PaymentLastFailureResolver
{
    public function __invoke(Payments $payment): ?PaymentLogs
    {
        $classified = PaymentLogs::query()->where('payments_id', $payment->id)->latestClassified()->first();

        if ($classified !== null || $payment->status !== PaymentStatusEnum::FAILED->value) {
            return $classified;
        }

        $lastLog = PaymentLogs::query()->where('payments_id', $payment->id)->latestOfPayment()->first();

        if ($lastLog === null) {
            return null;
        }

        $inferred = PaymentFailureClassification::inferredFromLastEvent($lastLog->event_type);
        $lastLog->fill($inferred->toLogColumns());

        return $lastLog;
    }
}
