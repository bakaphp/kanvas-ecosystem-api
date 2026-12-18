<?php

declare(strict_types=1);

namespace Kanvas\Souk\Shipping\Enums;

enum FreeShippingReasonEnum: string
{
    case THRESHOLD = 'threshold';
    case COUPON = 'coupon';
}
