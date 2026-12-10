<?php

declare(strict_types=1);

namespace Kanvas\Souk\Payments\Enums;

enum PaymentFailureStepEnum: string
{
    case SETUP = 'setup';
    case DIRECTORY = 'directory';
    case AUTHENTICATION = 'authentication';
    case RISK_DECISION = 'risk_decision';
    case AUTHORIZATION = 'authorization';
    case CAPTURE = 'capture';
    case REVERSAL = 'reversal';
}
