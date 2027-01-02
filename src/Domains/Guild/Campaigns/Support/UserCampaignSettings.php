<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Enums\UserCampaignSettingEnum;

final class UserCampaignSettings
{
    public function __construct(
        private readonly AppInterface $app,
    ) {
    }

    public function allowedCompanyId(): ?int
    {
        $value = $this->app->get(UserCampaignSettingEnum::ALLOWED_COMPANY_ID->value);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    public function sizeCap(): int
    {
        return $this->positiveInt(UserCampaignSettingEnum::SIZE_CAP, UserCampaignSettingEnum::DEFAULT_SIZE_CAP);
    }

    public function retentionDays(): int
    {
        return $this->positiveInt(
            UserCampaignSettingEnum::RETENTION_DAYS,
            UserCampaignSettingEnum::DEFAULT_RETENTION_DAYS
        );
    }

    public function ratePerMinute(): int
    {
        return $this->positiveInt(
            UserCampaignSettingEnum::RATE_PER_MINUTE,
            UserCampaignSettingEnum::DEFAULT_RATE_PER_MINUTE
        );
    }

    public function dailyCap(): int
    {
        return $this->nonNegativeInt(UserCampaignSettingEnum::DAILY_CAP);
    }

    public function minDaysBetweenCampaigns(): int
    {
        $days = $this->nonNegativeInt(UserCampaignSettingEnum::MIN_DAYS_BETWEEN_CAMPAIGNS);
        $retentionDays = $this->retentionDays();

        if ($days > $retentionDays) {
            throw new ValidationException(
                'marketing_min_days_between_campaigns cannot be longer than the ' . $retentionDays
                . '-day retention of sent recipient rows, because the cap reads those rows.'
            );
        }

        return $days;
    }

    public function excludedRoleNames(): array
    {
        $value = $this->app->get(UserCampaignSettingEnum::EXCLUDED_ROLES->value);
        $names = is_array($value) ? $value : Str::commaList(is_string($value) ? $value : null);

        return array_values(array_filter(array_map(Str::trimmedStringOrNull(...), $names)));
    }

    private function positiveInt(UserCampaignSettingEnum $setting, int $default): int
    {
        $value = $this->app->get($setting->value);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }

    private function nonNegativeInt(UserCampaignSettingEnum $setting): int
    {
        $value = $this->app->get($setting->value);

        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
