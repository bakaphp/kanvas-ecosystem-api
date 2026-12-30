<?php

declare(strict_types=1);

namespace Kanvas\Companies\Enums;

/**
 * The `type` of an entry in the `special_days` company setting:
 * `[{"date": "2026-12-26", "type": "full_day", "name": "Inventory count"}]`.
 */
enum SpecialDayTypeEnum: string
{
    case FULL_DAY = 'full_day';
    case HALF_DAY = 'half_day';
}
