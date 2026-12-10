<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Enums;

enum PaymentFailureReasonEnum: string
{
    case INSUFFICIENT_FUNDS = 'insufficient_funds';
    case CARD_DECLINED = 'card_declined';
    case EXPIRED_CARD = 'expired_card';
    case INVALID_CARD_DATA = 'invalid_card_data';
    case CARD_NOT_ENABLED_ONLINE = 'card_not_enabled_online';
    case LIMIT_EXCEEDED = 'limit_exceeded';
    case CARD_NOT_ENROLLED = 'card_not_enrolled';
    case DIRECTORY_UNAVAILABLE = 'directory_unavailable';
    case AUTHENTICATION_FAILED = 'authentication_failed';
    case AUTHENTICATION_INCONCLUSIVE = 'authentication_inconclusive';
    case AUTHENTICATION_ABANDONED = 'authentication_abandoned';
    case ECI_NOT_ACCEPTED = 'eci_not_accepted';
    case FRAUD_RULE = 'fraud_rule';
    case HELD_FOR_REVIEW = 'held_for_review';
    case GATEWAY_ERROR = 'gateway_error';
    case GATEWAY_UNCONFIRMED = 'gateway_unconfirmed';
    case VELOCITY_LIMIT = 'velocity_limit';
    case PLATFORM_ERROR = 'platform_error';
    case POST_AUTHORIZATION_ERROR = 'post_authorization_error';
    case SETUP_NOT_RECORDED = 'setup_not_recorded';
    case UNCLASSIFIED = 'unclassified';
}
