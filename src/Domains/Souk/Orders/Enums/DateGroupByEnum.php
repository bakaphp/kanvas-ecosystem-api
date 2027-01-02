<?php

declare(strict_types=1);

namespace Kanvas\Souk\Orders\Enums;

// @TODO: move to baka/Enums if we need it in other places
enum DateGroupByEnum: string
{
    case DAY = 'day';
    case WEEK = 'week';
    case MONTH = 'month';

    public function periodStartSql(string $date): string
    {
        return match ($this) {
            self::DAY => "DATE({$date})",
            self::WEEK => "DATE(DATE_SUB({$date}, INTERVAL WEEKDAY({$date}) DAY))",
            self::MONTH => "DATE_FORMAT({$date}, '%Y-%m-01')",
        };
    }
}
