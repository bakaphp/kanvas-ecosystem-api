<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Enums;

enum FreeShippingMixedCartEnum: string
{
    case ALL_OR_NOTHING = 'all_or_nothing';
    case PRORATED = 'prorated';
}
