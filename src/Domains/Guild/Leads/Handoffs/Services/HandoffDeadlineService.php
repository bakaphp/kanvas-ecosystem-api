<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUrgencyEnum;
use Kanvas\Guild\Leads\Models\Lead;

final class HandoffDeadlineService
{
    /**
     * The urgency a handoff ends up with and when it is due. A specific timing with no time is a
     * normal handoff: there is nothing to wait for.
     *
     * @return array{0: HandoffUrgencyEnum, 1: CarbonImmutable}
     */
    public static function for(Lead $lead, HandoffUrgencyEnum $urgency, ?CarbonInterface $scheduledFor): array
    {
        if ($urgency === HandoffUrgencyEnum::SPECIFIC_TIMING && $scheduledFor !== null) {
            return [$urgency, $scheduledFor->toImmutable()];
        }

        if ($urgency === HandoffUrgencyEnum::SPECIFIC_TIMING) {
            $urgency = HandoffUrgencyEnum::NORMAL;
        }

        return [$urgency, CarbonImmutable::now()->addMinutes(self::minutes($lead, $urgency))];
    }

    /** The company's own window, else the app's, else ours. */
    public static function minutes(Lead $lead, HandoffUrgencyEnum $urgency): int
    {
        $setting = (string) $urgency->minutesSetting();
        $configured = $lead->company->get($setting) ?? $lead->app->get($setting);

        return is_numeric($configured) && (int) $configured > 0
            ? (int) $configured
            : (int) $urgency->defaultMinutes();
    }
}
