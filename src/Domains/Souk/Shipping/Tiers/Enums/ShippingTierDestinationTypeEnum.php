<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Tiers\Enums;

enum ShippingTierDestinationTypeEnum: string
{
    case COUNTRY = 'country';
    case REGION = 'region';
}
