<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Enums;

enum FreeShippingConditionOperatorEnum: string
{
    case IN = 'in';
    case NOT_IN = 'not_in';
}
