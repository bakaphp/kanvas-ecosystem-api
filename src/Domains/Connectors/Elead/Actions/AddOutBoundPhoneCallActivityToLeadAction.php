<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Elead\Actions;

use DateTime;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Kanvas\Connectors\Elead\Entities\SalesActivities;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * Logs the call that stops eLead's clock, once per lead: the lead is stamped after eLead takes it.
 */
class AddOutBoundPhoneCallActivityToLeadAction
{
    private const int LOCK_SECONDS = 60;
    private const int LOCK_WAIT_SECONDS = 30;

    public function __construct(
        protected Lead $lead
    ) {
    }

    /**
     * @return string|null the eLead activity, null when an earlier run already logged it
     */
    public function execute(string $name, string $comment): ?string
    {
        if (empty($this->lead->get(CustomFieldEnum::OPPORTUNITY_ID->value))) {
            throw new InvalidArgumentException('Lead does not have an opportunity id set');
        }

        return Cache::lock('elead-response-clock-' . $this->lead->getId(), self::LOCK_SECONDS)->block(
            self::LOCK_WAIT_SECONDS,
            fn (): ?string => $this->logOnce($name, $comment)
        );
    }

    private function logOnce(string $name, string $comment): ?string
    {
        if (! empty($this->lead->get(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value))) {
            return null;
        }

        $activity = SalesActivities::createComplete(
            $this->lead->app,
            $this->lead->company,
            [
                'opportunityId' => $this->lead->get(CustomFieldEnum::OPPORTUNITY_ID->value),
                'activityName' => $name,
                'activityType' => SalesActivities::findActivityTypeId(
                    $this->lead->app,
                    $this->lead->company,
                    'Phone Call'
                ),
                'comments' => $comment,
                'completedDate' => new DateTime('now', new DateTimeZone('UTC'))->format(SalesActivities::DATE_FORMAT),
                'message' => [],
            ]
        );

        $this->lead->set(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value, now()->toDateTimeString());

        return $activity->activityId;
    }
}
