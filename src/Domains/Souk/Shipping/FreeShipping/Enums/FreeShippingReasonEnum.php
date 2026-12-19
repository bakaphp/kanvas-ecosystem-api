<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\FreeShipping\Enums;

enum FreeShippingReasonEnum: string
{
    case THRESHOLD = 'threshold';
    case COUPON = 'coupon';
}
