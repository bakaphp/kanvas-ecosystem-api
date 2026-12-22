<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Tookan\Enums;

use Kanvas\Souk\Shipping\Details\Enums\ShippingStatusEnum;

enum TookanJobStatusEnum: int
{
    case ASSIGNED = 0;
    case STARTED = 1;
    case SUCCESSFUL = 2;
    case FAILED = 3;
    case IN_PROGRESS = 4;
    case UNASSIGNED = 5;
    case ACCEPTED = 6;
    case DECLINED = 7;
    case CANCELLED = 8;
    case DELETED = 9;
    case ON_HOLD = 10;

    public function shippingStatus(): ?ShippingStatusEnum
    {
        return match ($this) {
            self::ASSIGNED, self::ACCEPTED => ShippingStatusEnum::BOOKED,
            self::STARTED, self::IN_PROGRESS => ShippingStatusEnum::IN_TRANSIT,
            self::SUCCESSFUL => ShippingStatusEnum::DELIVERED,
            self::FAILED => ShippingStatusEnum::EXCEPTION,
            self::CANCELLED, self::DELETED => ShippingStatusEnum::CANCELLED,
            self::UNASSIGNED, self::DECLINED, self::ON_HOLD => null,
        };
    }
}
