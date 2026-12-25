<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Enums;

enum ShippingTierPricingModeEnum: string
{
    case CARRIER = 'carrier';
    case CARRIER_PLUS = 'carrier_plus';
    case FIXED = 'fixed';
}
