<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Enums;

enum PaymentFailureSourceEnum: string
{
    case ISSUER = 'issuer';
    case CARD_NETWORK = 'card_network';
    case RISK_RULES = 'risk_rules';
    case GATEWAY = 'gateway';
    case PLATFORM = 'platform';
    case UNKNOWN = 'unknown';
}
