<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\DataTransferObject;

use Kanvas\Souk\Payments\Enums\PaymentFailureReasonEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureSourceEnum;
use Kanvas\Souk\Payments\Enums\PaymentFailureStepEnum;

class PaymentFailureClassification
{
    public const string AUTHORIZED_EVENT = 'payment_authorized';

    public const string INITIATED_EVENT = 'payment_initiated';

    public function __construct(
        public readonly PaymentFailureSourceEnum $source,
        public readonly PaymentFailureReasonEnum $reason,
        public readonly ?PaymentFailureStepEnum $step = null,
    ) {
    }

    public function toLogColumns(): array
    {
        return [
            'failure_source' => $this->source->value,
            'failure_step' => $this->step?->value,
            'failure_reason' => $this->reason->value,
        ];
    }

    public static function unclassified(): self
    {
        return new self(PaymentFailureSourceEnum::UNKNOWN, PaymentFailureReasonEnum::UNCLASSIFIED);
    }

    public static function postAuthorization(PaymentFailureStepEnum $step = PaymentFailureStepEnum::CAPTURE): self
    {
        return new self(
            PaymentFailureSourceEnum::PLATFORM,
            PaymentFailureReasonEnum::POST_AUTHORIZATION_ERROR,
            $step
        );
    }

    public static function setupNotRecorded(): self
    {
        return new self(
            PaymentFailureSourceEnum::UNKNOWN,
            PaymentFailureReasonEnum::SETUP_NOT_RECORDED,
            PaymentFailureStepEnum::SETUP
        );
    }

    public static function inferredFromLastEvent(?string $eventType): self
    {
        return match ($eventType) {
            self::AUTHORIZED_EVENT => self::postAuthorization(),
            self::INITIATED_EVENT => self::setupNotRecorded(),
            default => self::unclassified(),
        };
    }
}
