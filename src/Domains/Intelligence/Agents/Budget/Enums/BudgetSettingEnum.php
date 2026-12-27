<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Budget\Enums;

enum BudgetSettingEnum: string
{
    /** Company setting: what all its agents together may spend in a day, in USD. Unset means no limit. */
    case COMPANY_DAILY_BUDGET = 'agents_daily_budget_usd';
}
