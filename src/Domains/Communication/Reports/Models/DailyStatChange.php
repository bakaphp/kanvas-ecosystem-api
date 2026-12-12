<?php

declare(strict_types=1);

namespace Kanvas\Communication\Reports\Models;

/**
 * One delivery write's change to a daily total, waiting for `DailyStat::fold()`. Same columns as the
 * totals, so a report reads both with the same scope.
 */
class DailyStatChange extends DailyStat
{
    protected $table = 'communication_daily_stat_changes';
}
