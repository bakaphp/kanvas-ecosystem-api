<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Enums;

enum UserCampaignSettingEnum: string
{
    case ALLOWED_COMPANY_ID = 'user_campaign_allowed_company_id';
    case SIZE_CAP = 'user_campaign_size_cap';
    case EXCLUDED_ROLES = 'user_campaign_excluded_roles';
    case MIN_DAYS_BETWEEN_CAMPAIGNS = 'marketing_min_days_between_campaigns';
    case RETENTION_DAYS = 'user_campaign_retention_days';
    case RATE_PER_MINUTE = 'user_campaign_rate_per_minute';
    case DAILY_CAP = 'user_campaign_daily_cap';

    public const int DEFAULT_SIZE_CAP = 50000;
    public const int DEFAULT_RETENTION_DAYS = 30;
    public const int DEFAULT_RATE_PER_MINUTE = 120;
    public const int PROBLEM_ROWS_RETENTION_DAYS = 180;
    public const int EVENT_ROWS_RETENTION_DAYS = 180;
}
