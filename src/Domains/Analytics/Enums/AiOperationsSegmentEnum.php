<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Enums;

enum AiOperationsSegmentEnum: string
{
    case NEW = 'NEW';
    case EXISTING = 'EXISTING';
    case BOUNCED = 'BOUNCED';
    case DURING_HOURS = 'DURING_HOURS';
    case AFTER_HOURS = 'AFTER_HOURS';
    case EMAIL = 'EMAIL';
    case MESSAGING = 'MESSAGING';
    case UNASSIGNED_OWNER = 'UNASSIGNED_OWNER';
    case UNASSIGNED_SOURCE = 'UNASSIGNED_SOURCE';

    /**
     * A segment only splits a metric whose rows carry what it reads: the hours and channel of the
     * first reply or the booking, the bounce of a send.
     */
    public function appliesTo(AiOperationsMetricEnum $metric): bool
    {
        $engaged = [AiOperationsMetricEnum::NEW_ENGAGED, AiOperationsMetricEnum::EXISTING_ENGAGED];
        $timed = [...$engaged, AiOperationsMetricEnum::AI_APPOINTMENTS];

        return match ($this) {
            self::NEW,
            self::EXISTING,
            self::UNASSIGNED_OWNER,
            self::UNASSIGNED_SOURCE => $metric !== AiOperationsMetricEnum::TEST_LEADS,
            self::BOUNCED => $metric === AiOperationsMetricEnum::MESSAGES_SENT,
            self::DURING_HOURS, self::AFTER_HOURS => in_array($metric, $timed, true),
            self::EMAIL, self::MESSAGING => in_array($metric, $engaged, true),
        };
    }
}
