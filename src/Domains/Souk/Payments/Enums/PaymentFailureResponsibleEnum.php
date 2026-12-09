<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Enums;

use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureClassification;

enum PaymentFailureResponsibleEnum: string
{
    case CUSTOMER = 'customer';
    case BANK = 'bank';
    case GATEWAY = 'gateway';
    case PLATFORM_ERROR = 'platform_error';
    case PLATFORM_PROTECTION = 'platform_protection';
    case UNCONFIRMED = 'unconfirmed';
    case UNCLASSIFIED = 'unclassified';

    public static function fromClassification(PaymentFailureClassification $classification): self
    {
        $source = $classification->source;
        $reason = $classification->reason;

        return match (true) {
            in_array($reason, [
                PaymentFailureReasonEnum::GATEWAY_UNCONFIRMED,
                PaymentFailureReasonEnum::HELD_FOR_REVIEW,
            ], true) => self::UNCONFIRMED,
            in_array($reason, [
                PaymentFailureReasonEnum::VELOCITY_LIMIT,
                PaymentFailureReasonEnum::ECI_NOT_ACCEPTED,
            ], true) => self::PLATFORM_PROTECTION,
            $source === PaymentFailureSourceEnum::ISSUER && in_array($reason, [
                PaymentFailureReasonEnum::INSUFFICIENT_FUNDS,
                PaymentFailureReasonEnum::EXPIRED_CARD,
                PaymentFailureReasonEnum::INVALID_CARD_DATA,
                PaymentFailureReasonEnum::CARD_NOT_ENABLED_ONLINE,
                PaymentFailureReasonEnum::LIMIT_EXCEEDED,
                PaymentFailureReasonEnum::AUTHENTICATION_ABANDONED,
            ], true) => self::CUSTOMER,
            $source === PaymentFailureSourceEnum::ISSUER,
            $reason === PaymentFailureReasonEnum::CARD_NOT_ENROLLED => self::BANK,
            in_array($source, [
                PaymentFailureSourceEnum::CARD_NETWORK,
                PaymentFailureSourceEnum::RISK_RULES,
                PaymentFailureSourceEnum::GATEWAY,
            ], true) => self::GATEWAY,
            $source === PaymentFailureSourceEnum::PLATFORM => self::PLATFORM_ERROR,
            default => self::UNCLASSIFIED,
        };
    }
}
