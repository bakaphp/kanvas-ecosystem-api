<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Actions\Timeline;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Enums\LeadTimelineEventEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadTimelineService;

/**
 * A person added to a lead that is already running gets the lead's events in their conversation too.
 * Nothing new is written: the events the lead already has are filed on them.
 */
final class AttachLeadEventsToPersonAction
{
    public function __construct(
        private readonly Lead $lead,
        private readonly People $people,
    ) {
    }

    public function execute(): void
    {
        $timeline = new LeadTimelineService($this->lead);

        if (! $timeline->isEnabled()) {
            return;
        }

        $channels = new PeopleChannelService();

        foreach ($timeline->events() as $message) {
            // A settings reset is one person's, never the lead's.
            if (($message->message['event'] ?? null) === LeadTimelineEventEnum::SETTINGS_RESET->value) {
                continue;
            }

            $channels->placeOnPersonChannel($message, $this->people);
        }
    }
}
